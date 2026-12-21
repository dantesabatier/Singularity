<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Model\Conversation;
use App\Model\Message;
use App\Model\MessageRound;
use App\Model\ToolCall;
use App\Tests\Support\CoreDataTestCase;
use PHPUnit\Framework\Attributes\Test;
use Sabatier\Service\LLM\LLMMessageRole;

final class ConversationRoundsTest extends CoreDataTestCase
{
    /** Each answer keeps the usage of its own run, read from the message that closed it. */
    #[Test]
    public function everyAnswerShowsItsOwnUsage(): void
    {
        $conversation = new Conversation($this->context);
        $conversation->addMessagesObject($this->makeMessage(LLMMessageRole::user, "First"));
        $conversation->addMessagesObject($this->makeMessage(LLMMessageRole::assistant, null, hasToolCall: true));
        $conversation->addMessagesObject($this->makeMessage(LLMMessageRole::assistant, "Answer", 12000, 500));
        $conversation->addMessagesObject($this->makeMessage(LLMMessageRole::user, "Second"));
        $conversation->addMessagesObject($this->makeMessage(LLMMessageRole::assistant, "Another", 100, 20));

        $this->assertSame(["0/0", "12000/500", "0/0", "100/20"], $this->usage($conversation));
    }

    /** An interrupted run leaves a message without text, and the retry answers in the same round: both were paid for. */
    #[Test]
    public function anInterruptedRunAddsUpWithItsRetry(): void
    {
        $conversation = new Conversation($this->context);
        $conversation->addMessagesObject($this->makeMessage(LLMMessageRole::user, "First"));
        $conversation->addMessagesObject($this->makeMessage(LLMMessageRole::assistant, null, 1000, 10, true));
        $this->assertSame(["0/0", "1000/10"], $this->usage($conversation));

        $retried = new Conversation($this->context);
        $retried->addMessagesObject($this->makeMessage(LLMMessageRole::assistant, null, 1000, 10, true));
        $retried->addMessagesObject($this->makeMessage(LLMMessageRole::assistant, "Answer", 2000, 20));
        $this->assertSame(["3000/30"], $this->usage($retried));
    }

    #[Test]
    public function aRoundAddsUpTheCacheUsageOfItsRuns(): void
    {
        $conversation = new Conversation($this->context);
        $conversation->addMessagesObject($this->makeMessage(LLMMessageRole::assistant, null, 1000, 10, true, 800));
        $conversation->addMessagesObject($this->makeMessage(LLMMessageRole::assistant, "Answer", 3000, 20, cacheCreationInputTokens: 100, cacheReadInputTokens: 2000));

        $round = $conversation->rounds->first;
        $this->assertSame([900, 2000], [$round?->cacheCreationInputTokens, $round?->cacheReadInputTokens]);
    }

    private function makeMessage(LLMMessageRole $role, ?string $content, int $inputTokens = 0, int $outputTokens = 0, bool $hasToolCall = false, int $cacheCreationInputTokens = 0, int $cacheReadInputTokens = 0): Message
    {
        $message = new Message($this->context);
        $message->role = $role;
        $message->content = $content;
        $message->inputTokens = $inputTokens;
        $message->outputTokens = $outputTokens;
        $message->cacheCreationInputTokens = $cacheCreationInputTokens;
        $message->cacheReadInputTokens = $cacheReadInputTokens;
        if ($hasToolCall) {
            $message->addToolCallsObject(new ToolCall($this->context));
        }
        return $message;
    }

    /** @return list<string> */
    private function usage(Conversation $conversation): array
    {
        return array_values($conversation->rounds->map(fn(MessageRound $round): string => "$round->inputTokens/$round->outputTokens")->array);
    }
}
