<?php

declare(strict_types=1);

namespace App\Model;

/** Where a tool call of the Assistant stands. */
enum ToolCallStatus: int
{
    case pending = 0;
    case completed = 1;
    case error = 2;
    /** It writes, and waits for the user to accept or reject it. */
    case awaitingApproval = 3;
    case rejected = 4;
}
