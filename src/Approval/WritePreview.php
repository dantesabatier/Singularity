<?php

declare(strict_types=1);

namespace App\Approval;

use Sabatier\Foundation\ArrayClass;

/** What a write the model asked for would do, for the user to decide whether to accept it. */
final readonly class WritePreview
{
    /**
     * @param string $action What it does, in a word or two.
     * @param string $title What it does it to.
     * @param string|null $detail Where that is, such as the entity of an attribute or the folder of a project.
     * @param ArrayClass<WritePreviewSection> $sections What changes.
     * @param string|null $notice What the user should know when the sections cannot say it.
     * @param bool $isAcceptable Whether it may be accepted. One whose effect could not be worked out may only be rejected.
     */
    public function __construct(public string $action, public string $title, public ?string $detail = null, public ArrayClass $sections = new ArrayClass(), public ?string $notice = null, public bool $isAcceptable = true)
    {
    }
}
