<?php

declare(strict_types=1);

namespace App\Model;

use Sabatier\Foundation\ArrayClass;

/** Pairs the message that carries a round's text with every tool call folded into that round. */
final class MessageRound
{
    public int $pendingToolCallCount {
        get => $this->toolCalls->filter(fn(ToolCall $toolCall): bool => $toolCall->status === ToolCallStatus::pending)->count;
    }

    public int $failedToolCallCount {
        get => $this->toolCalls->filter(fn(ToolCall $toolCall): bool => $toolCall->status === ToolCallStatus::error)->count;
    }

    public int $awaitingToolCallCount {
        get => $this->toolCalls->filter(fn(ToolCall $toolCall): bool => $toolCall->status === ToolCallStatus::awaitingApproval)->count;
    }

    public int $rejectedToolCallCount {
        get => $this->toolCalls->filter(fn(ToolCall $toolCall): bool => $toolCall->status === ToolCallStatus::rejected)->count;
    }

    /**
     * @param Message $message The message that carries the round's text and identity.
     * @param ArrayClass<ToolCall> $toolCalls Every tool call of the round, including those folded in from preceding text-less messages.
     * @param int<0, max> $inputTokens The input tokens of the runs that ended in this round, or `0` when none was recorded.
     * @param int<0, max> $outputTokens The output tokens of the runs that ended in this round, or `0` when none was recorded.
     * @param int<0, max> $cacheCreationInputTokens The part of `$inputTokens` the provider wrote to its prompt cache.
     * @param int<0, max> $cacheReadInputTokens The part of `$inputTokens` the provider read from its prompt cache.
     */
    public function __construct(public readonly Message $message, public readonly ArrayClass $toolCalls, public readonly int $inputTokens = 0, public readonly int $outputTokens = 0, public readonly int $cacheCreationInputTokens = 0, public readonly int $cacheReadInputTokens = 0)
    {
    }
}
