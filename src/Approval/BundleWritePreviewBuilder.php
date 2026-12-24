<?php

declare(strict_types=1);

namespace App\Approval;

use App\Bundles\ModelBundle;
use App\Model\Entity;
use App\Model\ModelMap;
use App\Model\Project;
use Exception;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\Predicates\Predicate;
use Sabatier\Foundation\URL;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;

/** Says which files of a project a tool would write. */
final class BundleWritePreviewBuilder
{
    /** @var WritePreview Its files are named by their place inside the project's folder, which the detail gives. */
    private(set) WritePreview $writePreview {
        /**
         * @throws Exception
         */
        get {
            if (isset($this->writePreview)) {
                return $this->writePreview;
            }
            $action = match ($this->toolName) {
                "generate_subclasses" => "Generate classes",
                "extract_localizables" => "Extract localizables",
                default => "Save project"
            };
            $project = $this->project;
            $bundleURL = $project?->url;
            if ($project === null || $bundleURL === null) {
                return $this->writePreview = new WritePreview($action, $project->name ?? "Project " . (int)$this->arguments[ManagedObjectObjectIDKey], notice: $project === null ? "That project does not exist, so nothing would be written." : "The project has no folder, so nothing would be written.");
            }
            $rows = $this->toolName === "extract_localizables" ? $this->catalogRows : $this->classRows->appendingContentsOf($this->modelRows($project, $bundleURL));
            return $this->writePreview = new WritePreview($action, $project->name, $bundleURL->path, new ArrayClass([new WritePreviewSection("Files it writes", $rows)]));
        }
    }
    private ?Project $project {
        /**
         * @throws Exception
         */
        get {
            $request = Project::fetchRequest();
            $request->predicate = Predicate::format("%K = %d", new ArrayClass([ManagedObjectObjectIDKey, (int)$this->arguments[ManagedObjectObjectIDKey]]));
            return $this->context->fetch($request)->first;
        }
    }
    /** @var ArrayClass<WritePreviewRow> */
    private ArrayClass $classRows {
        get {
            $names = $this->toolName === "generate_subclasses" ? $this->project?->model?->entities->map(fn(Entity $entity): string => $entity->name) : null;
            return $names === null || $names->isEmpty ? new ArrayClass() : new ArrayClass([new WritePreviewRow("src/Model", "One class per entity: {$names->sort()->join(", ")}")]);
        }
    }
    /** @var ArrayClass<WritePreviewRow> The languages are the ones the tool takes when the model names none. */
    private ArrayClass $catalogRows {
        get {
            $languages = $this->arguments["languages"];
            $languages = $languages instanceof ArrayClass && !$languages->isEmpty ? $languages : new ArrayClass(["en", "es"]);
            return new ArrayClass([new WritePreviewRow("Resources", "Translation catalogs: {$languages->join(", ")}")]);
        }
    }

    /**
     * @param ManagedObjectContext $context The context the project is read in.
     * @param string $toolName The name of the tool.
     * @param Dictionary<mixed> $arguments Its arguments, as the model wrote them.
     */
    public function __construct(private readonly ManagedObjectContext $context, private readonly string $toolName, private readonly Dictionary $arguments)
    {
    }

    /**
     * @param Project $project
     * @param URL $bundleURL
     * @return ArrayClass<WritePreviewRow>
     * @throws Exception
     */
    private function modelRows(Project $project, URL $bundleURL): ArrayClass
    {
        $modelBundle = new ModelBundle($bundleURL, $bundleURL->lastPathComponent);
        /** @var Dictionary<string> $files */
        $files = new Dictionary();
        if ($project->model !== null) {
            $files[$this->relativePath($modelBundle->currentVersionURL, $bundleURL)] = "The model";
        }
        $project->modelMaps->filter(fn(ModelMap $modelMap): bool => $modelMap->sourceModelURL !== null)->forEach(function (ModelMap $modelMap) use ($files, $modelBundle, $bundleURL): void {
            $files[$this->relativePath($modelBundle->urlForMappingModelNamed($modelMap->name), $bundleURL)] = "A mapping model";
        });
        // Saving never replaces these two, so they are only worth telling when it would create them.
        new ArrayClass([".env", "src/Delegate.php"])->filter(fn(string $path): bool => !FileManager::default()->fileExists($bundleURL->appendingPathComponent($path)->path))->forEach(function (string $path) use ($files): void {
            $files[$path] = "Created, because it is missing";
        });
        return $files->map(fn(string $description, string $path): WritePreviewRow => new WritePreviewRow($path, $description));
    }

    private function relativePath(URL $url, URL $bundleURL): string
    {
        return ltrim(str_replace($bundleURL->path, "", $url->path), "/\\");
    }
}
