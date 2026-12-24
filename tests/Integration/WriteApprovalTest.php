<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Approval\WritePreview;
use App\Approval\WritePreviewBuilder;
use App\Approval\WritePreviewRow;
use App\Approval\WritePreviewSection;
use App\LLM\ConversationRunner;
use App\LLM\IsolatedToolExecutor;
use App\Model\Attribute;
use App\Model\Conversation;
use App\Model\Entity;
use App\Model\Message;
use App\Model\Project;
use App\Model\ToolCall;
use App\Model\ToolCallStatus;
use App\Tests\Support\ScriptedLLMClient;
use App\Tests\Support\SQLCoreDataTestCase;
use Exception;
use Override;
use PHPUnit\Framework\Attributes\Test;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\FileManager;
use Sabatier\Service\AccessPolicy;
use Sabatier\Service\Application;
use Sabatier\Service\LLM\LLMExecutionPolicy;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMRun;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\MCP\Response\ToolDescriptor;
use Sabatier\Service\MCP\Schema\AttributeSchemaFactory;
use Sabatier\Service\MCP\Schema\ModelDescriptor;
use Sabatier\Service\MCP\Schema\ModelSchemaExtractor;
use Sabatier\Service\MCP\Schema\PredicateGuideFactory;
use Sabatier\Service\MCP\Schema\SchemaLocalizer;
use Sabatier\Service\MCP\Schema\VocabularyRepository;
use Sabatier\Service\PublicAccessPolicy;
use Throwable;

/** Covers the writes that wait for the user: that none runs before the answer, what each answer does, and what the user is told before giving it. */
final class WriteApprovalTest extends SQLCoreDataTestCase
{
    private Project $project;
    private Entity $book;
    private Conversation $conversation;
    private AccessPolicy $accessPolicy;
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
        $this->project = $this->makeProject();
        $this->book = $this->makeEntity($this->project->model ?? self::fail("Project has no model"), "Book");
        $this->conversation = new Conversation($this->context);
        $this->conversation->title = "Authors";
        $this->conversation->provider = "anthropic";
        $this->context->save();
    }

    #[Override]
    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $_SERVER = $this->server;
            Application::shared()->accessPolicy = $this->accessPolicy;
        }
        parent::tearDown();
    }

    /** The catalogue is asked rather than listed, so a tool added tomorrow has to wait too.
     * @throws Throwable
     */
    #[Test]
    public function everyToolServiceMarksAsWritingWaits(): void
    {
        $executor = new IsolatedToolExecutor($this->context);
        $names = $executor->tools->map(fn(ToolDescriptor $tool): string => $tool->name)->filter(fn(string $name): bool => !$executor->isReadOnly($this->call("c", $name, [])));
        $this->assertTrue($names->containsElement("run_job") && $names->containsElement("purge_history"));
        $this->ask("Do it all", $this->turn(...$names->map(fn(string $name): LLMToolCall => $this->call($name, $name, []))));
        $this->assertEqualsCanonicalizing($names->array, $this->conversation->awaitingToolCalls->map(fn(ToolCall $toolCall): string => $toolCall->name)->array);
    }

    /** @throws Throwable */
    #[Test]
    public function aWaitingToolWritesNoFile(): void
    {
        $name = "generate_subclasses";
        $run = $this->ask("Do it", $this->turn($this->call("c1", $name, ["objectID" => $this->identifier($this->project)])));
        $this->assertSame(LLMRunStopReason::writeApprovalRequired, $run->stopReason);
        $this->assertSame([ToolCallStatus::awaitingApproval], $this->statuses());
        $this->assertNull($this->stored()->interruption);
        $this->assertFalse(FileManager::default()->fileExists($this->project->url?->appendingPathComponent("src")->path ?? ""));
    }

    /** @throws Throwable */
    #[Test]
    public function anAcceptedCallRunsOnceAndTheRunGoesOn(): void
    {
        $this->ask("Add an author", $this->turn($this->call("c1", "create", $this->attribute("author"))));
        $this->assertSame(["name"], $this->attributeNames());
        $toolCall = $this->conversation->awaitingToolCalls->first ?? self::fail("Nothing waits");
        $this->runner()->answer($toolCall, true);
        $this->assertSame(["author", "name"], $this->attributeNames());
        $this->assertTrue($this->conversation->awaitingToolCalls->isEmpty);

        $run = $this->runner(new LLMTurn("Added it.", new ArrayClass()))->run($this->conversation, "system");
        $this->assertTrue($run->isComplete);
        $this->assertSame("Added it.", $this->stored()->messages->last?->content);
        $this->assertSame([ToolCallStatus::completed], $this->statuses());
    }

    /** @throws Throwable */
    #[Test]
    public function aRejectedCallChangesNothingAndTheModelIsTold(): void
    {
        $this->ask("Add an author", $this->turn($this->call("c1", "create", $this->attribute("author"))));
        $this->runner()->answer($this->conversation->awaitingToolCalls->first ?? self::fail("Nothing waits"), false);
        $this->assertSame(["name"], $this->attributeNames());
        $this->assertSame([ToolCallStatus::rejected], $this->statuses());
        $this->assertStringContainsString("rejected this call", $this->storedCalls()->first?->result ?? "");
    }

    /** @throws Throwable */
    #[Test]
    public function anotherMessageApprovesNothing(): void
    {
        $this->ask("Add an author", $this->turn($this->call("c1", "create", $this->attribute("author"))));
        $this->ask("Never mind", new LLMTurn("All right.", new ArrayClass()));
        $this->assertSame(["name"], $this->attributeNames());
        $this->assertSame([ToolCallStatus::rejected], $this->statuses());
        $this->assertStringContainsString("wrote another message instead", $this->storedCalls()->first?->result ?? "");
    }

    /** Each write of a round is a decision of its own: accepting one says nothing of the next.
     * @throws Throwable
     */
    #[Test]
    public function everyCallOfARoundIsAnsweredApart(): void
    {
        $this->ask("Add both", $this->turn($this->call("c1", "create", $this->attribute("author")), $this->call("c2", "create", $this->attribute("isbn"))));
        $this->assertSame(2, $this->conversation->awaitingToolCalls->count);
        $toolCall = $this->conversation->awaitingToolCalls->first(fn(ToolCall $toolCall): bool => $toolCall->identifier === "c2") ?? self::fail("The second call does not wait");
        $this->runner()->answer($toolCall, true);
        $this->assertSame(["isbn", "name"], $this->attributeNames());
        $this->assertSame(["c1"], $this->conversation->awaitingToolCalls->map(fn(ToolCall $toolCall): string => $toolCall->identifier)->array);
    }

    /** @throws Throwable */
    #[Test]
    public function aCreationShowsItsValuesAndWhereItGoes(): void
    {
        $preview = $this->preview("create", $this->attribute("author"));
        $this->assertSame("Create", $preview->action);
        $this->assertStringContainsString("author", $preview->title);
        $rows = $this->rows($preview);
        $this->assertContains("author", $rows);
        $this->assertContains("string", $rows);
        $this->assertContains("Book", $rows);
        $this->assertTrue($preview->isAcceptable);
    }

    /** @throws Throwable */
    #[Test]
    public function aChangeShowsWhatItReplaces(): void
    {
        $preview = $this->preview("update", ["entityName" => "Entity", "objectID" => $this->identifier($this->book), "values" => ["name" => "Volume"]]);
        $this->assertStringContainsString("Book", $preview->title);
        /** @var WritePreviewRow $row */
        $row = $preview->sections->first?->rows->first ?? self::fail("The change is not shown");
        $this->assertSame(["Book", "Volume"], [$row->previousValue, $row->value]);
        $this->assertSame(1, $preview->sections->first->rows->count);

        $same = $this->preview("update", ["entityName" => "Entity", "objectID" => $this->identifier($this->book), "values" => ["name" => "Book"]]);
        $this->assertTrue($same->sections->isEmpty);
        $this->assertNotNull($same->notice);
    }

    /** @throws Throwable */
    #[Test]
    public function aDeletionTellsWhatGoesWithIt(): void
    {
        $preview = $this->preview("delete", ["entityName" => "Entity", "objectID" => $this->identifier($this->book)]);
        $this->assertStringContainsString("Bookstore", $preview->detail ?? "");
        $deleted = $preview->sections->first(fn(WritePreviewSection $section): bool => $section->title === "Also deleted") ?? self::fail("The cascade is not told");
        $this->assertSame(["1"], $deleted->rows->map(fn(WritePreviewRow $row): string => $row->value)->array);
    }

    /** A list replaces the stored one, so the attribute it leaves out is deleted without being named.
     * @throws Throwable
     */
    #[Test]
    public function aShorterListTellsWhatItDeletes(): void
    {
        $this->book->addPropertiesObject($this->makeAttribute("isbn"));
        $this->context->save();
        $kept = $this->book->properties->first ?? self::fail("The entity has no properties");
        $preview = $this->preview("update", ["entityName" => "Entity", "objectID" => $this->identifier($this->book), "values" => ["properties" => [["objectID" => (int)$kept->objectID->referenceObject, "entityName" => "Attribute"]]]]);
        $deleted = $preview->sections->first(fn(WritePreviewSection $section): bool => str_starts_with($section->title, "Deleted")) ?? self::fail("The loss is not told");
        $this->assertSame(["1"], $deleted->rows->map(fn(WritePreviewRow $row): string => $row->value)->array);
    }

    /** @throws Throwable */
    #[Test]
    public function theProjectToolsNameTheirFolderAndFiles(): void
    {
        $arguments = ["objectID" => $this->identifier($this->project)];
        $save = $this->preview("save_project", $arguments);
        $this->assertSame("Bookstore", $save->title);
        $this->assertSame($this->project->url?->path, $save->detail);
        $this->assertContains("Resources/{$this->project->url?->lastPathComponent}.mom", $this->labels($save));
        $this->assertNotContains("src/Model", $this->labels($save));

        $classes = $this->preview("generate_subclasses", $arguments);
        $this->assertContains("src/Model", $this->labels($classes));
        $this->assertStringContainsString("Book", implode(" ", $this->rows($classes)));

        $localizables = $this->preview("extract_localizables", [...$arguments, "languages" => ["fr"]]);
        $this->assertSame(["Translation catalogs: fr"], $this->rows($localizables));
    }

    /** @throws Throwable */
    #[Test]
    public function aJobAndAPurgeSayWhatTheyAre(): void
    {
        $this->assertSame("Cleanup", $this->preview("run_job", ["job" => "Cleanup"])->title);
        $this->assertStringContainsString("nothing would be deleted", $this->preview("purge_history", [])->notice ?? "");
        $purge = $this->preview("purge_history", ["beforeTransaction" => 40]);
        $this->assertStringContainsString("before that point", $purge->notice ?? "");
        $this->assertSame(["40"], $this->rows($purge));
    }

    /** @throws Throwable */
    #[Test]
    public function whatCannotBeWorkedOutCanOnlyBeRejected(): void
    {
        $log = ini_set("error_log", $this->temporaryURL("errors", "log")->path);
        try {
            $this->assertFalse($this->preview("delete", ["entityName" => "Nothing", "objectID" => 1])->isAcceptable);
        } finally {
            ini_set("error_log", (string)$log);
        }
    }

    /** @throws Throwable */
    private function ask(string $content, LLMTurn ...$turns): LLMRun
    {
        $message = new Message($this->context);
        $message->role = LLMMessageRole::user;
        $message->content = $content;
        $this->conversation->addMessagesObject($message);
        return $this->runner(...$turns)->run($this->conversation, "system", $message);
    }

    /** The policy is the editor's: it approves nothing. */
    private function runner(LLMTurn ...$turns): ConversationRunner
    {
        return new ConversationRunner($this->context, $this->project, new ScriptedLLMClient(new ArrayClass($turns)), new IsolatedToolExecutor($this->context), new LLMExecutionPolicy());
    }

    private function turn(LLMToolCall ...$calls): LLMTurn
    {
        return new LLMTurn(null, new ArrayClass($calls));
    }

    /** @param array<string, mixed> $arguments */
    private function call(string $id, string $name, array $arguments): LLMToolCall
    {
        return new LLMToolCall($id, $name, ScriptedLLMClient::arguments($arguments));
    }

    /** @return array<string, mixed> */
    private function attribute(string $name): array
    {
        return ["entityName" => "Attribute", "values" => ["name" => $name, "type" => 700, "lazyDestinationEntityName" => "", "lazyInverseRelationshipName" => "", "entityProperty" => ["objectID" => $this->identifier($this->book)]]];
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws Throwable
     */
    private function preview(string $name, array $arguments): WritePreview
    {
        $toolCall = new ToolCall($this->context);
        $toolCall->identifier = "preview";
        $toolCall->name = $name;
        $toolCall->arguments = ScriptedLLMClient::arguments($arguments);
        $preview = new WritePreviewBuilder($this->context, new ModelDescriptor(new ModelSchemaExtractor($this->context, new AttributeSchemaFactory()), new VocabularyRepository(), new SchemaLocalizer(), new PredicateGuideFactory())->schema, $toolCall)->writePreview;
        $this->context->delete($toolCall);
        return $preview;
    }

    /** @return array<string> */
    private function rows(WritePreview $preview): array
    {
        return $preview->sections->flatMap(fn(WritePreviewSection $section): ArrayClass => $section->rows->map(fn(WritePreviewRow $row): string => $row->value))->array;
    }

    /** @return array<string> */
    private function labels(WritePreview $preview): array
    {
        return $preview->sections->flatMap(fn(WritePreviewSection $section): ArrayClass => $section->rows->map(fn(WritePreviewRow $row): string => $row->label))->array;
    }

    private function identifier(Project|Entity $object): int
    {
        return (int)$object->objectID->referenceObject;
    }

    /** @throws Exception */
    private function stored(): Conversation
    {
        return $this->makeContext()->fetch(Conversation::fetchRequest())->first ?? self::fail("The conversation was not stored");
    }

    /**
     * @return ArrayClass<ToolCall>
     * @throws Exception
     */
    private function storedCalls(): ArrayClass
    {
        return $this->makeContext()->fetch(ToolCall::fetchRequest());
    }

    /**
     * @return array<ToolCallStatus>
     * @throws Exception
     */
    private function statuses(): array
    {
        return $this->storedCalls()->map(fn(ToolCall $toolCall): ToolCallStatus => $toolCall->status)->array;
    }

    /**
     * @return array<string>
     * @throws Exception
     */
    private function attributeNames(): array
    {
        return $this->makeContext()->fetch(Attribute::fetchRequest())->map(fn(Attribute $attribute): string => $attribute->name)->sort()->array;
    }
}
