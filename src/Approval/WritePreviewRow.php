<?php

declare(strict_types=1);

namespace App\Approval;

/** One line of what a write changes. */
final readonly class WritePreviewRow
{
    /**
     * @param string $label What changes.
     * @param string $value What it is left as.
     * @param string|null $previousValue What it is today, or `null` when there is nothing to compare with.
     */
    public function __construct(public string $label, public string $value, public ?string $previousValue = null)
    {
    }
}
