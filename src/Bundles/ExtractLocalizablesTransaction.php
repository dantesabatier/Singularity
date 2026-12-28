<?php

declare(strict_types=1);

namespace App\Bundles;

use App\Model\Project;
use Exception;
use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Bundle;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\LocalizationExtraction;
use Sabatier\Foundation\LocalizationExtractor;
use Sabatier\Foundation\URL;
use function Sabatier\Foundation\fatal_error;

/**
 * Extracts the `localized_string()` calls of a generated project into its own
 * gettext catalogs. Wraps the Foundation `LocalizationExtractor` around the
 * project's bundle, so Singularity provides this capability to every project
 * it authors without each project shipping an extraction script of its own.
 */
final class ExtractLocalizablesTransaction implements Transaction
{
    /** @var LocalizationExtraction|null What the extraction did, or `null` until it runs. */
    private(set) ?LocalizationExtraction $extraction = null;

    /**
     * @param Project $project The project whose source tree is scanned.
     * @param ArrayClass<string>|null $languages The language codes to extract, or `null` for those the project declares in its `Info.plist` and those it already has a catalog for.
     */
    public function __construct(private readonly Project $project, private readonly ?ArrayClass $languages = null)
    {
    }

    /**
     * @throws Exception
     */
    #[Override]
    public function execute(): void
    {
        $url = $this->project->url ?? fatal_error("Project has no URL");
        $bundle = Bundle::bundleWithURL($url);
        $extractor = new LocalizationExtractor($bundle, $this->languages ?? $this->projectLanguages($bundle));
        $this->extraction = $extractor->extract();
    }

    /**
     * @return ArrayClass<string>
     * @throws Exception
     */
    private function projectLanguages(Bundle $bundle): ArrayClass
    {
        $fileManager = FileManager::default();
        $resources = $bundle->bundleURL->appendingPathComponent("Resources");
        /** @var ArrayClass<URL> $directories */
        $directories = $fileManager->fileExists($resources->path) ? $fileManager->contentsOfDirectory($resources) : new ArrayClass();
        // A catalog the project never declared is still its own, and leaving it out would let it fall behind in silence.
        $undeclared = $directories->filter(fn(URL $url): bool => $url->hasDirectoryPath && !$bundle->localizations->containsElement($url->lastPathComponent) && $fileManager->fileExists($url->appendingPathComponent("LC_MESSAGES")->appendingPathComponent("Localizable")->appendingPathExtension("po")->path))->map(fn(URL $url): string => $url->lastPathComponent)->sort();
        $languages = $bundle->localizations->appendingContentsOf($undeclared);
        return $languages->isEmpty ? new ArrayClass(["en"]) : $languages;
    }
}
