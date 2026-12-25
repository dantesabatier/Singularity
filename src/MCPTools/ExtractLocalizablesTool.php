<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace App\MCPTools;

use App\Bundles\ExtractLocalizablesTransaction;
use App\Model\Project;
use Exception;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\LocalizationCatalog;
use Sabatier\Foundation\LocalizationExtraction;
use Sabatier\Service\MCP\Response\ContentItem;
use Sabatier\Service\MCP\Tools\WriteTool;
use Sabatier\Service\NotFoundException;
use function Sabatier\Foundation\fatal_error;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;

/** Extracts a project's localizable strings into its gettext catalogs, as **Extract Localizables…** does in the editor's menu. */
final class ExtractLocalizablesTool extends WriteTool
{
    #[Override]
    protected(set) string $name = "extract_localizables";
    #[Override]
    protected(set) bool $isOpenWorld = false;
    #[Override]
    protected(set) array $inputSchema = [
        "type" => "object",
        "properties" => [
            ManagedObjectObjectIDKey => [
                "type" => "integer",
                "description" => "objectID of the Project whose localizable strings should be extracted.",
            ],
            "languages" => [
                "type" => "array",
                "items" => ["type" => "string"],
                "description" => "Language codes to write a catalog for, as a JSON array: [\"en\", \"es\", \"pt_BR\"]. Omit for the languages of the project: the ones its Info.plist declares and the ones it already has a catalog for.",
            ],
        ],
        "required" => [ManagedObjectObjectIDKey],
    ];
    #[Override]
    public ?string $authorizationResource {
        get => "Project";
    }
    /** @var ArrayClass<string>|null The requested languages, or `null` for those of the project. Each is refused unless it is a language code, because it names a directory inside the project. */
    private ?ArrayClass $languages {
        /** @noinspection PhpStrictTypeCheckingInspection */
        get {
            if (isset($this->languages)) {
                return $this->languages;
            }
            $argument = $this->arguments["languages"];
            if ($argument === null) {
                return $this->languages = null;
            }
            $languages = $argument instanceof ArrayClass && !$argument->isEmpty ? $argument : fatal_error("languages must be a non-empty JSON array of language codes, such as [\"en\", \"es\"]");
            return $this->languages = $languages->map(fn(mixed $language): string => is_string($language) && preg_match("/^[a-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/D", $language) === 1 ? $language : fatal_error("languages holds a value that is not a language code. Use codes such as \"en\", \"es\" or \"pt_BR\"."));
        }
    }

    /**
     * @return ArrayClass<ContentItem>
     * @throws Exception
     */
    #[Override]
    protected function executeCore(): ArrayClass
    {
        /** @var int $objectID */
        $objectID = $this->arguments[ManagedObjectObjectIDKey] ?? fatal_error("objectID is required");
        $languages = $this->languages;
        /** @var Dictionary<mixed> $extraction */
        $extraction = new Dictionary();
        try {
            $result = $this->modify($this->entity("Project"), $objectID, function (Project $project) use ($languages, $extraction): void {
                $transaction = new ExtractLocalizablesTransaction($project, $languages);
                $transaction->execute();
                $extraction->merge($this->summary($transaction->extraction ?? fatal_error("The extraction left no report")));
            });
            $result["extraction"] = $extraction;
            return $this->jsonResult($result);
        } catch (NotFoundException) {
            throw new NotFoundException("Project $objectID was not found");
        }
    }

    /**
     * @return Dictionary<mixed>
     */
    private function summary(LocalizationExtraction $extraction): Dictionary
    {
        return new Dictionary([
            "catalogs" => $extraction->catalogs->map(fn(LocalizationCatalog $catalog): Dictionary => new Dictionary(["language" => $catalog->language, "added" => $catalog->added->count, "untranslated" => $catalog->untranslated])),
            "truncatedFiles" => $extraction->truncatedFiles,
        ]);
    }
}
