<?php

declare(strict_types=1);

namespace App\Approval;

/** What a write does to objects it does not name. */
enum ConsequenceKind
{
    /** They are deleted with it. */
    case deleted;
    /** They remain, without the relationship. */
    case unlinked;
    /** They belonged to another object and no longer do. */
    case moved;
}
