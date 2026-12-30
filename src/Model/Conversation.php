<?php

declare(strict_types=1);

namespace App\Model;

use Override;
use Sabatier\CoreData\ManagedObject;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Date;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Set;
use Sabatier\Service\LLM\LLMConversationSummary;
use Sabatier\Service\LLM\LLMMessageRole;

/**
 * @property Date $creationDate
 * @property Date|null $lastModifiedDate
 * @property string $title
 * @property string $provider
 * @property int<0, max> $totalTokens
 * @property int<0, max> $inputTokens
 * @property int<0, max> $outputTokens
 * @property float $cost
 * @property string|null $summary
 * @property int<0, max> $summarizedMessageCount
 * @property int<0, max> $contextTokens
 * @property int<0, max> $compactionDeferredTokens
 * @property Project|null $project
 * @property Set<Message> $messages
 * @property Interruption|null $interruption
 * @property Project|null $selectingProject
 * @method void addMessagesObject(Message $object)
 * @method void removeMessagesObject(Message $object)
 * @method void addMessages(Set<Message> $objects)
 * @method void removeMessages(Set<Message> $objects)
 * @method Set<Message> intersectMessages(Set<Message> $objects)
 * @method void setMessages(Set<Message> $objects)
 */
final class Conversation extends ManagedObject
{
    /** @var Dictionary<mixed> */
    public Dictionary $dictionaryRepresentation {
        get => new Dictionary(["objectID" => $this->objectID, "title" => $this->title, "provider" => $this->provider, "messages" => $this->messages->map(fn(Message $message): Dictionary => $message->dictionaryRepresentation), "interruption" => $this->interruption?->dictionaryRepresentation]);
    }
    /** @var LLMConversationSummary|null What the model receives in place of the oldest messages, or `null` when it receives them all. */
    public ?LLMConversationSummary $LLMSummary {
        get => $this->summary === null || $this->summarizedMessageCount === 0 ? null : new LLMConversationSummary($this->summary, $this->summarizedMessageCount);
        set {
            $this->summary = $value?->text;
            $this->summarizedMessageCount = $value->messageCount ?? 0;
        }
    }
    /** @var Set<ToolCall> The writes the user has yet to accept or reject. Only the last message may hold them, because the next one closes them. */
    public Set $awaitingToolCalls {
        get => $this->messages->last?->toolCalls->filter(fn(ToolCall $toolCall): bool => $toolCall->status === ToolCallStatus::awaitingApproval) ?? new Set();
    }
    /** @var ArrayClass<MessageRound> The messages as they are read, with the consecutive rounds that carry no text folded onto the next assistant message that does: the agent loop persists one message per round, so three queries read as a single "Used 3 tools". A message with content closes the group, because its text and its calls belong together, and a last round left without a reply keeps the message carrying it so the block is not lost. Token usage is added up the same way: an interrupted run and its retry share a round, and each recorded its own on its last message. */
    public ArrayClass $rounds {
        get {
            if (isset($this->rounds)) {
                return $this->rounds;
            }
            /** @var ArrayClass<MessageRound> $rounds */
            $rounds = new ArrayClass();
            /** @var ArrayClass<ToolCall> $pending */
            $pending = new ArrayClass();
            $carrier = null;
            $inputTokens = 0;
            $outputTokens = 0;
            $cacheCreationInputTokens = 0;
            $cacheReadInputTokens = 0;
            foreach ($this->messages as $message) {
                if ($message->role === LLMMessageRole::assistant && $message->content === null) {
                    $pending->appendContentsOf($message->toolCalls->map(fn(ToolCall $toolCall): ToolCall => $toolCall));
                    $carrier ??= $message;
                    $inputTokens += $message->inputTokens;
                    $outputTokens += $message->outputTokens;
                    $cacheCreationInputTokens += $message->cacheCreationInputTokens;
                    $cacheReadInputTokens += $message->cacheReadInputTokens;
                    continue;
                }
                if (!$pending->isEmpty && $message->role === LLMMessageRole::assistant) {
                    $rounds->append(new MessageRound($message, $pending->appendingContentsOf($message->toolCalls->map(fn(ToolCall $toolCall): ToolCall => $toolCall)), $inputTokens + $message->inputTokens, $outputTokens + $message->outputTokens, $cacheCreationInputTokens + $message->cacheCreationInputTokens, $cacheReadInputTokens + $message->cacheReadInputTokens));
                } else {
                    if ($carrier !== null) {
                        $rounds->append(new MessageRound($carrier, $pending, $inputTokens, $outputTokens, $cacheCreationInputTokens, $cacheReadInputTokens));
                    }
                    $rounds->append(new MessageRound($message, new ArrayClass($message->toolCalls->map(fn(ToolCall $toolCall): ToolCall => $toolCall)), $message->inputTokens, $message->outputTokens, $message->cacheCreationInputTokens, $message->cacheReadInputTokens));
                }
                $pending = new ArrayClass();
                $carrier = null;
                $inputTokens = 0;
                $outputTokens = 0;
                $cacheCreationInputTokens = 0;
                $cacheReadInputTokens = 0;
            }
            if ($carrier !== null) {
                $rounds->append(new MessageRound($carrier, $pending, $inputTokens, $outputTokens, $cacheCreationInputTokens, $cacheReadInputTokens));
            }
            return $this->rounds = $rounds;
        }
    }

    #[Override]
    public function willSave(): void
    {
        $this->title = $this->title |> trim(...);
        $this->lastModifiedDate = new Date();
    }
}
