<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\FileWriters\PlistFileWriter;
use App\LLM\IsolatedToolExecutor;
use App\Model\Project;
use App\Tests\Support\ScriptedLLMClient;
use App\Tests\Support\SQLCoreDataTestCase;
use Exception;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\PropertyListSerialization;
use Sabatier\Foundation\URL;
use Sabatier\Service\AccessPolicy;
use Sabatier\Service\Application;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMToolExecutionResult;
use Sabatier\Service\PublicAccessPolicy;
use const Sabatier\Foundation\kCFBundleLocalizationsKey;

/** Calls the tool by name, as the Assistant does, on a project whose source holds a localized string. */
final class ExtractLocalizablesToolTest extends SQLCoreDataTestCase
{
    private Project $project;
    private URL $bundleURL;
    private AccessPolicy $accessPolicy;
    private string $errorLog;
    /** @var array<array-key, mixed> */
    private array $server;

    /** @throws Exception */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->accessPolicy = Application::shared()->accessPolicy;
        Application::shared()->accessPolicy = new PublicAccessPolicy();
        $this->server = $_SERVER;
        $_SERVER = [...$_SERVER, "REQUEST_METHOD" => "POST", "REQUEST_URI" => "/assistant", "HTTP_HOST" => "localhost", "SERVER_NAME" => "localhost", "SERVER_PORT" => "80"];
        $this->errorLog = (string)ini_set("error_log", $this->temporaryURL("errors", "log")->path);
        $this->project = $this->makeProject();
        $this->bundleURL = $this->project->url ?? self::fail("Project has no url");
        new PlistFileWriter($this->bundleURL->appendingPathComponent("Info")->appendingPathExtension("plist"))->save();
        $source = $this->bundleURL->appendingPathComponent("src");
        FileManager::default()->createDirectory($source, true);
        FileManager::default()->createFile($source->appendingPathComponent("Greeting.php")->path, "<?php\n\necho localized_string(\"Good morning\");\n");
    }

    #[Override]
    protected function tearDown(): void
    {
        if (isset($this->errorLog)) {
            ini_set("error_log", $this->errorLog);
            $_SERVER = $this->server;
            Application::shared()->accessPolicy = $this->accessPolicy;
        }
        parent::tearDown();
    }

    /** @throws Exception */
    #[Test]
    public function withoutLanguagesItWritesTheOnesTheProjectDeclares(): void
    {
        $this->declareLanguages("fr", "de");
        $result = $this->extract();
        $this->assertFalse($result->isError, $result->text);
        $this->assertSame(["fr", "de"], array_column($this->extraction($result)["catalogs"], "language"));
        $this->assertStringContainsString("msgid \"Good morning\"", $this->catalog("fr"));
        $this->assertFalse(FileManager::default()->fileExists($this->catalogURL("es")->path));
    }

    /** @throws Exception */
    #[Test]
    public function aCatalogTheProjectNeverDeclaredIsKeptUpToDate(): void
    {
        $this->extract(["languages" => ["es"]]);
        FileManager::default()->createDirectory($this->bundleURL->appendingPathComponent("Resources")->appendingPathComponent("Images"), true);
        FileManager::default()->createFile($this->bundleURL->appendingPathComponent("src")->appendingPathComponent("Farewell.php")->path, "<?php\n\necho localized_string(\"Good night\");\n");
        $result = $this->extract();
        $this->assertFalse($result->isError, $result->text);
        $this->assertSame(["en", "es"], array_column($this->extraction($result)["catalogs"], "language"));
        $this->assertStringContainsString("msgid \"Good night\"", $this->catalog("es"));
    }

    /** @throws Exception */
    #[Test]
    public function aProjectThatDeclaresNoLanguageGetsAnEnglishCatalog(): void
    {
        $this->declareLanguages();
        $result = $this->extract();
        $this->assertFalse($result->isError, $result->text);
        $this->assertSame(["en"], array_column($this->extraction($result)["catalogs"], "language"));
    }

    /** @throws Exception */
    #[Test]
    public function itWritesOnlyTheLanguagesItIsGiven(): void
    {
        $result = $this->extract(["languages" => ["pt_BR"]]);
        $this->assertFalse($result->isError, $result->text);
        $this->assertStringContainsString("msgid \"Good morning\"", $this->catalog("pt_BR"));
        $this->assertFalse(FileManager::default()->fileExists($this->catalogURL("en")->path));
    }

    /** @throws Exception */
    #[Test]
    public function itAnswersWithWhatEachCatalogGainedAndStillLacks(): void
    {
        $this->declareLanguages("en", "es");
        $result = $this->extract();
        $this->assertFalse($result->isError, $result->text);
        $this->assertSame([
            "catalogs" => [["language" => "en", "added" => 1, "untranslated" => []], ["language" => "es", "added" => 1, "untranslated" => ["Good morning"]]],
            "truncatedFiles" => [],
        ], $this->extraction($result));
        $again = $this->extraction($this->extract());
        $this->assertSame([["language" => "en", "added" => 0, "untranslated" => []], ["language" => "es", "added" => 0, "untranslated" => ["Good morning"]]], $again["catalogs"]);
    }

    /** @throws Exception */
    #[Test]
    public function itNamesTheFilesWhoseStringsMayBeMissing(): void
    {
        $source = '<?php $date = strtotime("{$this->order->date->format("Y-m-d")} 23:59:59"); echo localized_string("Good night");';
        FileManager::default()->createFile($this->bundleURL->appendingPathComponent("src")->appendingPathComponent("Farewell.php")->path, $source);
        $result = $this->extract();
        $this->assertFalse($result->isError, $result->text);
        $this->assertSame(["src/Farewell.php"], $this->extraction($result)["truncatedFiles"]);
    }

    /** @throws Exception */
    #[Test]
    #[DataProvider("invalidLanguages")]
    public function aLanguageThatIsNotACodeIsRefusedBeforeAnythingIsWritten(mixed $languages): void
    {
        $result = $this->extract(["languages" => $languages]);
        $this->assertTrue($result->isError);
        $this->assertStringStartsWith("languages ", $result->text);
        $this->assertFalse(FileManager::default()->fileExists($this->bundleURL->appendingPathComponent("Resources")->path));
    }

    /** @return array<string, array{mixed}> */
    public static function invalidLanguages(): array
    {
        return [
            "a path" => [["en", "../../outside"]],
            "a bracketed string" => ["[\"en\"]"],
            "a number" => [[1]],
            "an empty list" => [[]],
        ];
    }

    /** @throws Exception */
    #[Test]
    public function aProjectThatDoesNotExistIsReportedByItsIdentifier(): void
    {
        $result = $this->extract(["objectID" => 999]);
        $this->assertTrue($result->isError);
        $this->assertStringContainsString("Project 999 was not found", $result->text);
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws Exception
     */
    private function extract(array $arguments = []): LLMToolExecutionResult
    {
        $arguments = ScriptedLLMClient::arguments(["objectID" => (int)$this->project->objectID->referenceObject, ...$arguments]);
        return new IsolatedToolExecutor($this->context)->execute(new LLMToolCall("c1", "extract_localizables", $arguments));
    }

    /** @return array<string, mixed> */
    private function extraction(LLMToolExecutionResult $result): array
    {
        /** @var array{extraction: array<string, mixed>} $answer */
        $answer = json_decode($result->text, true);
        return $answer["extraction"];
    }

    private function declareLanguages(string ...$languages): void
    {
        $url = $this->bundleURL->appendingPathComponent("Info")->appendingPathExtension("plist");
        $information = PropertyListSerialization::propertyListWithURL($url) ?? self::fail("The project has no Info.plist");
        $information[kCFBundleLocalizationsKey] = new ArrayClass($languages);
        FileManager::default()->createFile($url->path, PropertyListSerialization::data($information));
    }

    private function catalogURL(string $language): URL
    {
        return $this->bundleURL->appendingPathComponent("Resources")->appendingPathComponent($language)->appendingPathComponent("LC_MESSAGES")->appendingPathComponent("Localizable")->appendingPathExtension("po");
    }

    private function catalog(string $language): string
    {
        return (string)FileManager::default()->contents($this->catalogURL($language)->path);
    }
}
