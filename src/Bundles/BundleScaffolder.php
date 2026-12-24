<?php

declare(strict_types=1);

namespace App\Bundles;

use App\FileWriters\CliFileWriter;
use App\FileWriters\ComposerJsonFileWriter;
use App\FileWriters\DelegateFileWriter;
use App\FileWriters\DotEnvFileWriter;
use App\FileWriters\FileWriter;
use App\FileWriters\HtaccessFileWriter;
use App\FileWriters\IndexFileWriter;
use App\FileWriters\ModelFileWriter;
use App\FileWriters\PlistFileWriter;
use App\Model\Project;
use Exception;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\FileAttributeKey;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\URL;

/** Creates the directories and base files of a new project's bundle, leaving alone the files that already exist. */
final readonly class BundleScaffolder
{
    /**
     * @param URL $bundleURL The destination directory the bundle is scaffolded into.
     * @param Project $project The project whose model backs the generated bundle.
     * @param BundleGenerationOptions $options The optional capabilities to scaffold into the bundle.
     */
    public function __construct(private URL $bundleURL, private Project $project, private BundleGenerationOptions $options)
    {
    }

    /**
     * @throws Exception
     */
    public function scaffold(): void
    {
        $this->createDirectories();
        $this->createBaseFiles();
        $this->createModelIfNeeded();
    }

    /**
     * @throws Exception
     */
    private function createDirectories(): void
    {
        $fileManager = FileManager::default();
        $directories = new ArrayClass([$this->bundleURL, $this->bundleURL->appendingPathComponent("Resources"), $this->bundleURL->appendingPathComponent("Resources")->appendingPathComponent("en"), $this->bundleURL->appendingPathComponent("src")]);
        $attributes = new Dictionary([FileAttributeKey::posixPermissions => 0777]);
        foreach ($directories as $dirURL) {
            if (!$fileManager->fileExists($dirURL->path)) {
                $fileManager->createDirectory($dirURL, true, $attributes);
            }
        }
    }

    /**
     * @throws Exception
     */
    private function createBaseFiles(): void
    {
        $this->createIfMissing(new PlistFileWriter($this->bundleURL->appendingPathComponent("Info")->appendingPathExtension("plist")));
        $this->createIfMissing(new ComposerJsonFileWriter($this->bundleURL->appendingPathComponent("composer")->appendingPathExtension("json")));
        $this->createIfMissing(new DotEnvFileWriter($this->bundleURL->appendingPathComponent(".env"), $this->options));
        $this->createIfMissing(new HtaccessFileWriter($this->bundleURL->appendingPathComponent(".htaccess")));
        $this->createIfMissing(new IndexFileWriter($this->bundleURL->appendingPathComponent("index")->appendingPathExtension("php")));
        $this->createIfMissing(new CliFileWriter($this->bundleURL->appendingPathComponent("cli")->appendingPathExtension("php")));
        $this->createIfMissing(new DelegateFileWriter($this->bundleURL->appendingPathComponent("src")->appendingPathComponent("Delegate")->appendingPathExtension("php"), $this->options->withSecurity));
    }

    /**
     * @throws Exception
     */
    private function createModelIfNeeded(): void
    {
        $model = $this->project->model;
        if ($model && $model->isInserted) {
            $modelBundle = new ModelBundle($this->bundleURL, $this->bundleURL->lastPathComponent);
            new ModelFileWriter($modelBundle->currentVersionURL, $model)->save();
        }
    }

    /**
     * @throws Exception
     */
    private function createIfMissing(FileWriter $writer): void
    {
        $path = $writer->url->path;
        if (!FileManager::default()->fileExists($path)) {
            $writer->save();
        }
    }
}
