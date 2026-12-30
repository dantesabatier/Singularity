<?php

declare(strict_types=1);

namespace App\Model;

use Sabatier\Foundation\ArrayClass;

/** The conversations last used in one period, as the history lists them. */
final readonly class ConversationGroup
{
    /**
     * @param string $title The name of the period.
     * @param string $dateFormat How the period tells its conversations apart in time, as `Date::format()` takes it.
     * @param ArrayClass<Conversation> $conversations The conversations of the period, the last used first.
     */
    public function __construct(public string $title, public string $dateFormat, public ArrayClass $conversations)
    {
    }
}
