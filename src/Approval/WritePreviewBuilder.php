<?php

declare(strict_types=1);

namespace App\Approval;

use App\Model\ToolCall;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Service\MCP\Schema\ModelSchema;
use Throwable;

/** Says what a tool call waiting for the user would do. */
final class WritePreviewBuilder
{
    private(set) WritePreview $writePreview {
        get {
            if (isset($this->writePreview)) {
                return $this->writePreview;
            }
            try {
                return $this->writePreview = match ($this->toolCall->name) {
                    "create", "update", "delete" => new ObjectWritePreviewBuilder($this->context, $this->schema, $this->toolCall->name, $this->toolCall->arguments)->writePreview,
                    "save_project", "generate_subclasses", "extract_localizables" => new BundleWritePreviewBuilder($this->context, $this->toolCall->name, $this->toolCall->arguments)->writePreview,
                    "run_job" => new WritePreview("Run job", (string)$this->toolCall->arguments["job"], notice: "What a job writes is only known once it runs."),
                    "purge_history" => new WritePreview("Purge history", "Change history", sections: $this->argumentSections, notice: $this->toolCall->arguments->keys->contains(fn(string $key): bool => str_starts_with($key, "before")) ? "The history of changes before that point would be deleted." : "It does not say up to where, so nothing would be deleted."),
                    default => new WritePreview("Run", $this->toolCall->name, sections: $this->argumentSections)
                };
            } catch (Throwable $exception) {
                // The editor is drawn with this preview in it, so a failure here would leave the user without the page to reject the call on.
                error_log((string)$exception);
                return $this->writePreview = new WritePreview("Write", $this->toolCall->name, notice: "What this call would change could not be worked out, so it can only be rejected. {$exception->getMessage()}", isAcceptable: false);
            }
        }
    }
    /** @var ArrayClass<WritePreviewSection> What the model sends, which is all that is known of a tool without a description of its own. */
    private ArrayClass $argumentSections {
        get => $this->argumentSections ??= $this->toolCall->arguments->isEmpty ? new ArrayClass() : new ArrayClass([new WritePreviewSection("Arguments", $this->toolCall->arguments->map(fn(mixed $value, string $key): WritePreviewRow => new WritePreviewRow($key, is_string($value) ? $value : (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))))]);
    }

    /**
     * @param ManagedObjectContext $context The context the objects are read in.
     * @param ModelSchema $schema The schema, which knows the attributes that hold an enum.
     * @param ToolCall $toolCall The call.
     */
    public function __construct(private readonly ManagedObjectContext $context, private readonly ModelSchema $schema, private readonly ToolCall $toolCall)
    {
    }
}
