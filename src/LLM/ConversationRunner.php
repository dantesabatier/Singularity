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
use Sabatier\Foundation\Set;
use Sabatier\Service\LLM\LLMAgent;
use Sabatier\Service\LLM\LLMClient;
use Sabatier\Service\LLM\LLMConversationCompactor;
use Sabatier\Service\LLM\LLMConversationSummary;
use Sabatier\Service\LLM\LLMConversationTitler;
use Sabatier\Service\LLM\LLMExecutionPolicy;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMRun;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMToolCall;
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
    private const string rejectedResult = "The user rejected this call: it did not run and nothing changed. Do not repeat it; ask what they want instead or continue without it.";
    private const string unansweredResult = "The user did not approve this call and wrote another message instead: it did not run and nothing changed.";

    /**
     * @param ManagedObjectContext $context The context that holds the conversation and is saved around the run.
     * @param Project $project The project the conversation belongs to.
     * @param LLMClient $client The client of the selected provider and model.
     * @param LLMToolExecutor $toolExecutor Runs the tools the model calls.
     * @param LLMExecutionPolicy $executionPolicy Decides which writes run without asking. Every other one stops the run until the user answers it.
     * @param LLMConversationCompactor|null $compactor Summarizes the oldest turns of a long conversation, or `null` to always send every message.
     */
    public function __construct(private ManagedObjectContext $context, private Project $project, private LLMClient $client, private LLMToolExecutor $toolExecutor, private LLMExecutionPolicy $executionPolicy, private ?LLMConversationCompactor $compactor = null)
    {
    }

    /**
     * Carries out the user's answer to a write that stopped a run. An accepted call runs with the arguments that were stored, which are the ones the user was shown.
     *
     * @param ToolCall $toolCall The call that waits for the answer.
     * @param bool $isApproved Whether the user accepted it.
     * @throws Throwable
     */
    public function answer(ToolCall $toolCall, bool $isApproved): void
    {
        if (!$isApproved) {
            $this->reject($toolCall, self::rejectedResult);
            $this->context->save();
            return;
        }
        // It stops waiting before it runs: if something fails halfway, accepting it again would write twice.
        $toolCall->status = ToolCallStatus::pending;
        $this->context->save();
        try {
            $result = $this->toolExecutor->execute(new LLMToolCall($toolCall->identifier, $toolCall->name, $toolCall->arguments));
            $toolCall->result = $result->text;
            $toolCall->structuredContent = $result->structuredContent === null ? null : Dictionary::dictionaryWithArray($result->structuredContent);
            $toolCall->status = $result->isError ? ToolCallStatus::error : ToolCallStatus::completed;
        } catch (Throwable $exception) {
            error_log((string)$exception);
            $toolCall->result = "The call failed while it ran, so it may have changed something: {$exception->getMessage()}";
            $toolCall->status = ToolCallStatus::error;
        }
        $this->context->save();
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
        // Writing another message instead of answering approves nothing. The new message is already the last one, so every message is searched.
        foreach ($conversation->messages as $message) {
            $message->toolCalls->filter(fn(ToolCall $toolCall): bool => $toolCall->status === ToolCallStatus::awaitingApproval)->forEach(fn(ToolCall $toolCall) => $this->reject($toolCall, self::unansweredResult));
        }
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
        $summary = $this->compact($conversation, $history);
        $loop = new RecordingAgentLoop();
        $agent = new LLMAgent($this->client, $this->toolExecutor, executionPolicy: $this->executionPolicy, loop: $loop, toolDiscovery: new LLMToolDiscovery(new ArrayClass(["describe_model", "fetch"])));
        try {
            $run = $agent->run($history, $systemPrompt, $summary);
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

    /**
     * The stored measure belongs to the context before the summary, so it is cleared: if the run does not get to measure the new one, the next run estimates it.
     *
     * @param Conversation $conversation
     * @param ArrayClass<LLMMessage> $history
     * @throws Throwable
     */
    private function compact(Conversation $conversation, ArrayClass $history): ?LLMConversationSummary
    {
        if ($this->compactor === null) {
            return null;
        }
        $summary = $conversation->LLMSummary;
        $compaction = $this->compactor->compact($history, $conversation->contextTokens, $summary, $conversation->compactionDeferredTokens);
        $this->charge($conversation, $compaction->inputTokens, $compaction->outputTokens);
        $conversation->compactionDeferredTokens = $compaction->deferredTokens;
        if ($compaction->failureReason !== null) {
            error_log("The conversation could not be summarized: $compaction->failureReason");
        }
        if ($compaction->summary !== $summary) {
            $conversation->LLMSummary = $compaction->summary;
            $conversation->contextTokens = 0;
            $this->context->save();
        }
        return $compaction->summary;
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
        $callsToApprove = $this->callsToApprove($run);
        foreach ($run->toolCallResults as $result) {
            /** @var ToolCall|null $toolCall */
            $toolCall = $toolCallMap[$result->call->id];
            if ($toolCall === null) {
                continue;
            }
            if ($callsToApprove->containsElement($result->call->id)) {
                $toolCall->status = ToolCallStatus::awaitingApproval;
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
        $conversation->contextTokens = $run->contextTokens ?: $conversation->contextTokens;
        $this->recordInterruption($conversation, $run, !$callsToApprove->isEmpty);
    }

    /**
     * The writes of the last round that the run left undone: the one that stopped it and those behind it. One with unreadable arguments cannot be accepted, and one of a subagent is not in the conversation.
     *
     * @return Set<string>
     */
    private function callsToApprove(LLMRun $run): Set
    {
        if ($run->stopReason !== LLMRunStopReason::writeApprovalRequired) {
            return new Set();
        }
        /** @var ArrayClass<LLMToolCall> $toolCalls */
        $toolCalls = $run->messages->last(fn(LLMMessage $message): bool => $message->role === LLMMessageRole::assistant)?->toolCalls ?? new ArrayClass();
        return new Set($toolCalls->filter(fn(LLMToolCall $call): bool => $call->argumentsError === null && $this->toolExecutor->contains($call) && !$this->toolExecutor->isReadOnly($call) && !$this->executionPolicy->approvesWrite($call))->map(fn(LLMToolCall $call): string => $call->id));
    }

    private function reject(ToolCall $toolCall, string $result): void
    {
        $toolCall->result = $result;
        $toolCall->status = ToolCallStatus::rejected;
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

    /** The interruption is stored so the notice and its retry are still there when the conversation is opened again, and it is deleted as soon as a run completes. Waiting for the user's answer is not an interruption: the conversation already shows what is left to answer. */
    private function recordInterruption(Conversation $conversation, LLMRun $run, bool $isAwaitingApproval): void
    {
        $interruption = $conversation->interruption;
        if ($run->isComplete || $isAwaitingApproval) {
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
