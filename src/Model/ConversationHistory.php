<?php

declare(strict_types=1);

namespace App\Model;

use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Date;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\SortDescriptor;

/** Arranges the conversations of a project by when they were last used. */
final class ConversationHistory
{
    /** @var ArrayClass<ConversationGroup> The periods that hold a conversation, the most recent first. */
    public ArrayClass $groups {
        get {
            if (isset($this->groups)) {
                return $this->groups;
            }
            $conversations = new ArrayClass($this->conversations->map(fn(Conversation $conversation): Conversation => $conversation))->sorted([new SortDescriptor("lastModifiedDate", false)]);
            $today = strtotime("today", (int)$this->date->timeIntervalSince1970);
            $yesterday = strtotime("-1 day", $today);
            $lastWeek = strtotime("-7 days", $today);
            return $this->groups = new ArrayClass([
                $this->group("Today", "H:i", $conversations, $today, PHP_INT_MAX),
                $this->group("Yesterday", "H:i", $conversations, $yesterday, $today),
                $this->group("Previous 7 Days", "M j", $conversations, $lastWeek, $yesterday),
                $this->group("Older", "M j, Y", $conversations, PHP_INT_MIN, $lastWeek),
            ])->filter(fn(ConversationGroup $group): bool => !$group->conversations->isEmpty);
        }
    }

    /**
     * @param Set<Conversation> $conversations The conversations to arrange.
     * @param Date $date The moment the periods are counted back from.
     */
    public function __construct(private readonly Set $conversations, private readonly Date $date = new Date())
    {
    }

    /** @param ArrayClass<Conversation> $conversations */
    private function group(string $title, string $dateFormat, ArrayClass $conversations, int $start, int $end): ConversationGroup
    {
        return new ConversationGroup($title, $dateFormat, $conversations->filter(function (Conversation $conversation) use ($start, $end): bool {
            $time = $conversation->lastModifiedDate->timeIntervalSince1970 ?? 0.0;
            return $time >= $start && $time < $end;
        }));
    }
}
