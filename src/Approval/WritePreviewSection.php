<?php

declare(strict_types=1);

namespace App\Approval;

use Sabatier\Foundation\ArrayClass;

/** The lines of a write that belong together, such as the values of one object. */
final readonly class WritePreviewSection
{
    /**
     * @param string $title What they have in common.
     * @param ArrayClass<WritePreviewRow> $rows The lines.
     */
    public function __construct(public string $title, public ArrayClass $rows)
    {
    }
}
