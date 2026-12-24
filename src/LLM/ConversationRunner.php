<?php

declare(strict_types=1);

namespace App\LLM;

use App\Model\Conversation;
use App\Model\Interruption;
use App\Model\Message;
use App\Model\Project;
use App\Model\ToolCall;
use App\Model\ToolCallStatus;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\LLM\LLMAgent;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMConversationTitler;
use Sabatier\Service\LLM\LLMExecutionPolicy;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMRun;
use Sabatier\Service\LLM\LLMToolDiscovery;
use Sabatier\Service\LLM\LLMToolExecutor;
use Throwable;

/**
 * Runs the agent over a stored conversation and stores what it answered.
 *
 * The conversation is saved in its project before the agent starts, and again as soon as it stops, whatever stopped it: the tools write to the model while the run lasts, and those changes must never outlive the conversation that explains them.
 */
final readonly class ConversationRunner
{
    /**
     * @param ManagedObjectContext $context The context that holds the conversation and is saved around the run.
     * @param Project $project The project the conversation belongs to.
     * @param LLMClient $client The client of the selected provider and model.
     * @param LLMToolExecutor $toolExecutor Runs the tools the model calls.
     * @param LLMExecutionPolicy $executionPolicy Decides which writes the run may perform.
     */
    public function __construct(private ManagedObjectContext $context, private Project $project, private LLMClient $client, private LLMToolExecutor $toolExecutor, private LLMExecutionPolicy $executionPolicy)
    {
    }

    /**
     * The history is built with a `foreach` rather than `flatMap`: `messages` is a `Set`, whose `flatMap` projects into a `Set` and would not keep the order the model must read the conversation in.
     *
     * @param Conversation $conversation The conversation whose history the model receives.
     * @param string $systemPrompt The instructions sent on every turn.
     * @param Message|null $userMessage The message just added, whose images travel inline, or `null` when retrying.
     * @param ArrayClass<Dictionary<string>>|null $images The images of `$userMessage` as they arrived.
     * @throws Throwable
     */
    public function run(Conversation $conversation, string $systemPrompt, ?Message $userMessage = null, ?ArrayClass $images = null): LLMRun
    {
        /** @var ArrayClass<LLMMessage> $history */
        $history = new ArrayClass();
        foreach ($conversation->messages as $message) {
            if ($message === $userMessage) {
                $history->append(new LLMMessage(LLMMessageRole::user, $message->content, images: $images));
                continue;
            }
            $history->append($message->LLMMessage);
            foreach ($message->toolCalls as $toolCall) {
                $history->append($toolCall->LLMResult);
            }
        }
        $this->project->addConversationsObject($conversation);
        $this->project->selectedConversation = $conversation;
        $this->context->save();
        $loop = new RecordingAgentLoop();
        $agent = new LLMAgent($this->client, $this->toolExecutor, executionPolicy: $this->executionPolicy, loop: $loop, toolDiscovery: new LLMToolDiscovery(new ArrayClass(["describe_model", "fetch"])));
        try {
            $run = $agent->run($history, $systemPrompt);
        } catch (Throwable $exception) {
            // A fault in a tool is a defect to fix, so it is logged whole; the user keeps the conversation, with the calls that did run and a notice of what stopped it.
            error_log((string)$exception);
            $run = new LLMRun(new ArrayClass($loop->messages->dropFirst($history->count)), failureReason: $exception->getMessage());
            $this->record($conversation, $run);
            $this->context->save();
            return $run;
        }
        $this->record($conversation, $run);
        $this->context->save();
        if (trim($conversation->title) === "") {
            $this->entitle($conversation, $run);
            $this->context->save();
        }
        return $run;
    }

    /** @throws Throwable */
    private function record(Conversation $conversation, LLMRun $run): void
    {
        /** @var Dictionary<ToolCall> $toolCallMap */
        $toolCallMap = new Dictionary();
        $lastMessage = null;
        foreach ($run->messages as $llmMessage) {
            if ($llmMessage->role === LLMMessageRole::tool) {
                continue;
            }
            $message = new Message($this->context);
            $message->LLMMessage = $llmMessage;
            foreach ($message->toolCalls as $toolCall) {
                $toolCallMap[$toolCall->identifier] = $toolCall;
            }
            $conversation->addMessagesObject($message);
            $lastMessage = $message;
        }
        // The usage belongs to the whole run, subagents included, and cannot be split among its messages: the last one, which closes the run, keeps it.
        if ($lastMessage !== null) {
            $lastMessage->inputTokens = $run->inputTokens;
            $lastMessage->outputTokens = $run->outputTokens;
            $lastMessage->cacheCreationInputTokens = $run->cacheCreationInputTokens;
            $lastMessage->cacheReadInputTokens = $run->cacheReadInputTokens;
        }
        foreach ($run->toolCallResults as $result) {
            /** @var ToolCall|null $toolCall */
            $toolCall = $toolCallMap[$result->call->id];
            if ($toolCall === null) {
                continue;
            }
            $toolCall->result = $result->content;
            $toolCall->structuredContent = $result->structuredContent === null ? null : Dictionary::dictionaryWithArray($result->structuredContent);
            $toolCall->status = match (true) {
                $result->content === null => ToolCallStatus::pending,
                $result->isError => ToolCallStatus::error,
                default => ToolCallStatus::completed,
            };
        }
        $this->charge($conversation, $run->inputTokens, $run->outputTokens);
        $this->recordInterruption($conversation, $run);
    }

    /** Titles a conversation that has no title, from its first question and this run's answer. Only one that arrives untitled: a title the user typed is never replaced. It happens here rather than on creation so that a conversation whose first run was interrupted also gets one, on retry. */
    private function entitle(Conversation $conversation, LLMRun $run): void
    {
        $question = $conversation->messages->first(fn(Message $message): bool => $message->role === LLMMessageRole::user)?->content ?? "";
        $answer = $run->messages->last(fn(LLMMessage $message): bool => $message->role === LLMMessageRole::assistant && $message->content !== null)?->content;
        $turn = new LLMConversationTitler($this->client)->title($question, $answer);
        $conversation->title = (string)$turn->text;
        $this->charge($conversation, $turn->inputTokens, $turn->outputTokens);
    }

    /**
     * @param Conversation $conversation
     * @param int<0, max> $inputTokens
     * @param int<0, max> $outputTokens
     */
    private function charge(Conversation $conversation, int $inputTokens, int $outputTokens): void
    {
        $conversation->inputTokens += $inputTokens;
        $conversation->outputTokens += $outputTokens;
        $conversation->totalTokens = $conversation->inputTokens + $conversation->outputTokens;
    }

    /** The interruption is stored so the notice and its retry are still there when the conversation is opened again, and it is deleted as soon as a run completes. */
    private function recordInterruption(Conversation $conversation, LLMRun $run): void
    {
        $interruption = $conversation->interruption;
        if ($run->isComplete) {
            if ($interruption !== null) {
                $this->context->delete($interruption);
            }
            return;
        }
        $interruption ??= new Interruption($this->context);
        $interruption->stopReason = $run->stopReason;
        $interruption->failureReason = $run->failureReason;
        $conversation->interruption = $interruption;
    }
}
