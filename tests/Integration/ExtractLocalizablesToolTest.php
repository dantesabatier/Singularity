<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\LLM\IsolatedToolExecutor;
use App\Model\Project;
use App\Tests\Support\ScriptedLLMClient;
use App\Tests\Support\SQLCoreDataTestCase;
use Exception;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\URL;
use Sabatier\Service\AccessPolicy;
use Sabatier\Service\Application;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMToolExecutionResult;
use Sabatier\Service\PublicAccessPolicy;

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
    public function withoutLanguagesItWritesTheCatalogsOfTheMenuAction(): void
    {
        $result = $this->extract();
        $this->assertFalse($result->isError, $result->text);
        $this->assertStringContainsString("msgid \"Good morning\"", $this->catalog("en"));
        $this->assertStringContainsString("msgid \"Good morning\"", $this->catalog("es"));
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

    private function catalogURL(string $language): URL
    {
        return $this->bundleURL->appendingPathComponent("Resources")->appendingPathComponent($language)->appendingPathComponent("LC_MESSAGES")->appendingPathComponent("Localizable")->appendingPathExtension("po");
    }

    private function catalog(string $language): string
    {
        return (string)FileManager::default()->contents($this->catalogURL($language)->path);
    }
}
