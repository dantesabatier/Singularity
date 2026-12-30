<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Model\Conversation;
use App\Model\ConversationGroup;
use App\Model\ConversationHistory;
use App\Tests\Support\CoreDataTestCase;
use PHPUnit\Framework\Attributes\Test;
use Sabatier\Foundation\Date;
use Sabatier\Foundation\Set;

final class ConversationHistoryTest extends CoreDataTestCase
{
    /** The periods are counted in calendar days, so what was used an hour before midnight is already from yesterday. */
    #[Test]
    public function theConversationsAreGroupedByTheDayTheyWereLastUsed(): void
    {
        $history = $this->makeHistory([
            "Old" => "2026-11-02 10:00",
            "Morning" => "2026-12-30 08:00",
            "Midnight" => "2026-12-30 00:00",
            "Late" => "2026-12-29 23:00",
            "Monday" => "2026-12-28 12:00",
            "Limit" => "2026-12-23 00:00",
            "Past" => "2026-12-22 23:59",
        ]);

        $this->assertSame(["Today: Morning, Midnight", "Yesterday: Late", "Previous 7 Days: Monday, Limit", "Older: Past, Old"], $this->describe($history));
    }

    #[Test]
    public function aPeriodWithoutConversationsIsLeftOut(): void
    {
        $this->assertSame(["Older: Old"], $this->describe($this->makeHistory(["Old" => "2025-01-10 10:00"])));
        $this->assertSame([], $this->describe($this->makeHistory([])));
    }

    /** @param array<string, string> $dates The date each conversation was last used, by title. */
    private function makeHistory(array $dates): ConversationHistory
    {
        /** @var Set<Conversation> $conversations */
        $conversations = new Set();
        foreach ($dates as $title => $date) {
            $conversation = new Conversation($this->context);
            $conversation->title = $title;
            $conversation->lastModifiedDate = $this->makeDate($date);
            $conversations->insert($conversation);
        }
        return new ConversationHistory($conversations, $this->makeDate("2026-12-30 09:30"));
    }

    private function makeDate(string $date): Date
    {
        return Date::dateWithTimeIntervalSince1970((float)strtotime($date));
    }

    /** @return array<string> */
    private function describe(ConversationHistory $history): array
    {
        return $history->groups->map(fn(ConversationGroup $group): string => "$group->title: {$group->conversations->map(fn(Conversation $conversation): string => $conversation->title)->join(", ")}")->array;
    }
}
