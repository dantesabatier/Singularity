<?php

declare(strict_types=1);

namespace App\Tests\Integration;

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
use Closure;
use Exception;
use Override;
use PHPUnit\Framework\Attributes\Test;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Service\AccessPolicy;
use Sabatier\Service\Application;
use Sabatier\Service\LLM\LLMConversationCompactor;
use Sabatier\Service\LLM\LLMExecutionPolicy;
use Sabatier\Service\LLM\LLMMessage;
use Sabatier\Service\LLM\LLMMessageRole;
use Sabatier\Service\LLM\LLMProviderException;
use Sabatier\Service\LLM\LLMRun;
use Sabatier\Service\LLM\LLMRunStopReason;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMTurn;
use Sabatier\Service\PublicAccessPolicy;
use Throwable;
use TypeError;

/** Covers what is left in the store after a run, read by a context of its own as the next request would read it. */
final class ConversationRunnerTest extends SQLCoreDataTestCase
{
    private Project $project;
    private Entity $book;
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

    /** @throws Throwable */
    #[Test]
    public function theQuestionIsStoredInItsProjectBeforeTheModelAnswers(): void
    {
        $stored = null;
        $this->ask(function () use (&$stored): LLMTurn {
            $stored = $this->storedConversation();
            return new LLMTurn("Hello.", new ArrayClass());
        });
        $this->assertInstanceOf(Conversation::class, $stored);
        $this->assertSame("Bookstore", $stored->project?->name);
        $this->assertSame("Add an author", $stored->messages->first?->content);
    }

    /** Core Data keeps a refused object in its context, so sharing one lost the answer of every run in which the model made a single invalid call.
     * @throws Throwable
     */
    #[Test]
    public function aRefusedWriteLosesNeitherTheWritesAfterItNorTheAnswer(): void
    {
        $run = $this->ask(
            $this->call("c1", "create", ["entityName" => "Attribute", "values" => $this->attributeValues("Not Valid")]),
            $this->call("c2", "create", ["entityName" => "Attribute", "values" => $this->attributeValues("author")]),
            new LLMTurn("Added it.", new ArrayClass())
        );
        $this->assertTrue($run->isComplete);
        $conversation = $this->storedConversation();
        $this->assertNull($conversation->interruption);
        $this->assertSame("Added it.", $conversation->messages->last?->content);
        $this->assertSame([ToolCallStatus::error, ToolCallStatus::completed], $this->storedCalls($conversation)->map(fn(ToolCall $toolCall): ToolCallStatus => $toolCall->status)->array);
        $names = $this->makeContext()->fetch(Attribute::fetchRequest())->map(fn(Attribute $attribute): string => $attribute->name);
        $this->assertSame(["author", "name"], $names->sort()->array);
    }

    /** @throws Throwable */
    #[Test]
    public function aProgramFaultKeepsWhatTheRunHadDone(): void
    {
        $log = ini_set("error_log", $this->temporaryURL("errors", "log")->path);
        try {
            $run = $this->ask(
                $this->call("c1", "create", ["entityName" => "Attribute", "values" => $this->attributeValues("author")], "I will add it."),
                fn(): never => throw new TypeError("A tool broke.")
            );
        } finally {
            ini_set("error_log", (string)$log);
        }
        $this->assertFalse($run->isComplete);
        $conversation = $this->storedConversation();
        $this->assertSame("Bookstore", $conversation->project?->name);
        $this->assertSame("I will add it.", $conversation->messages->last?->content);
        $this->assertSame(ToolCallStatus::completed, $this->storedCalls($conversation)->first?->status);
        $this->assertSame(LLMRunStopReason::done, $conversation->interruption?->stopReason);
        $this->assertStringContainsString("A tool broke.", $conversation->interruption->message);
    }

    /** @throws Throwable */
    #[Test]
    public function aFailureOfTheProviderIsStoredWithItsReason(): void
    {
        $this->ask(fn(): never => throw new LLMProviderException("invalid x-api-key"), fn(): never => throw new LLMProviderException("invalid x-api-key"));
        $interruption = $this->storedConversation()->interruption;
        $this->assertSame(LLMRunStopReason::providerFailure, $interruption?->stopReason);
        $this->assertStringContainsString("invalid x-api-key", $interruption->message);
    }

    /** @throws Throwable */
    #[Test]
    public function aLongConversationIsStoredWithItsSummaryAndEveryMessage(): void
    {
        $conversation = $this->makeConversation("Add an author");
        $this->addMessage($conversation, LLMMessageRole::assistant, "Which type?");
        $question = $this->addMessage($conversation, LLMMessageRole::user, "A string");
        $client = new ScriptedLLMClient(new ArrayClass([new LLMTurn("The user wants an author.", new ArrayClass(), 100, 10), new LLMTurn("Done.", new ArrayClass(), 40, 5), new LLMTurn("Authors", new ArrayClass())]));

        $this->makeRunner($client, new LLMConversationCompactor($client, maximumTokens: 1, retainedTokens: 0))->run($conversation, "system", $question);

        $stored = $this->storedConversation();
        $this->assertSame("The user wants an author.", $stored->summary);
        $this->assertSame(2, $stored->summarizedMessageCount);
        $this->assertSame(45, $stored->contextTokens);
        $this->assertSame(140, $stored->inputTokens);
        $this->assertSame(155, $stored->totalTokens);
        $this->assertSame(4, $stored->messages->count);
    }

    /** @throws Throwable */
    #[Test]
    public function theSummaryIsStoredEvenWhenTheRunFails(): void
    {
        $conversation = $this->makeConversation("Add an author");
        $this->addMessage($conversation, LLMMessageRole::assistant, "Which type?");
        $question = $this->addMessage($conversation, LLMMessageRole::user, "A string");
        $failure = fn(): never => throw new LLMProviderException("invalid x-api-key");
        $client = new ScriptedLLMClient(new ArrayClass([new LLMTurn("The user wants an author.", new ArrayClass(), 100, 10), $failure, $failure]));

        $this->makeRunner($client, new LLMConversationCompactor($client, maximumTokens: 1, retainedTokens: 0))->run($conversation, "system", $question);

        $stored = $this->storedConversation();
        $this->assertSame("The user wants an author.", $stored->summary);
        $this->assertSame(0, $stored->contextTokens);
        $this->assertSame(LLMRunStopReason::providerFailure, $stored->interruption?->stopReason);
    }

    /** @throws Throwable */
    #[Test]
    public function anUnusableSummaryIsStoredAsAWaitAndTheRunGoesOn(): void
    {
        $conversation = $this->makeConversation(str_repeat("a", 300));
        $this->addMessage($conversation, LLMMessageRole::assistant, "Which type?");
        $question = $this->addMessage($conversation, LLMMessageRole::user, "A string");
        $client = new ScriptedLLMClient(new ArrayClass([new LLMTurn(" ", new ArrayClass(), 100, 10), new LLMTurn("Done.", new ArrayClass(), 40, 5), new LLMTurn("Authors", new ArrayClass())]));

        $this->makeRunner($client, new LLMConversationCompactor($client, maximumTokens: 40, retainedTokens: 0))->run($conversation, "system", $question);

        $stored = $this->storedConversation();
        $this->assertNull($stored->summary);
        $this->assertGreaterThan(100, $stored->compactionDeferredTokens);
        $this->assertSame(140, $stored->inputTokens);
        $this->assertSame(4, $stored->messages->count);
    }

    /** @throws Throwable */
    #[Test]
    public function selectingAnotherConversationKeepsThePreviousOneInTheProject(): void
    {
        $this->ask(new LLMTurn("Added it.", new ArrayClass()));
        $this->ask(new LLMTurn("Added it too.", new ArrayClass()));
        $project = $this->makeContext()->fetch(Project::fetchRequest())->first ?? self::fail("The project was not stored");
        $this->assertCount(2, $project->conversations);
        $this->assertNotNull($project->selectedConversation);
    }

    /**
     * Runs a question against scripted turns, the last of which is followed by the title of the conversation.
     * @throws Throwable
     */
    private function ask(LLMTurn|Closure ...$turns): LLMRun
    {
        $conversation = $this->makeConversation("Add an author");
        $client = new ScriptedLLMClient(new ArrayClass([...$turns, new LLMTurn("Authors", new ArrayClass())]));
        return $this->makeRunner($client)->run($conversation, "system", $conversation->messages->last);
    }

    private function makeRunner(ScriptedLLMClient $client, ?LLMConversationCompactor $compactor = null): ConversationRunner
    {
        return new ConversationRunner($this->context, $this->project, $client, new IsolatedToolExecutor($this->context), new LLMExecutionPolicy(writeApproval: fn(LLMToolCall $call): bool => true), $compactor);
    }

    private function makeConversation(string $question): Conversation
    {
        $conversation = new Conversation($this->context);
        $conversation->title = "";
        $conversation->provider = "anthropic";
        $this->addMessage($conversation, LLMMessageRole::user, $question);
        return $conversation;
    }

    private function addMessage(Conversation $conversation, LLMMessageRole $role, string $content): Message
    {
        $message = new Message($this->context);
        $message->role = $role;
        $message->content = $content;
        $conversation->addMessagesObject($message);
        return $message;
    }

    /** @param array<string, mixed> $arguments */
    private function call(string $id, string $name, array $arguments, ?string $text = null): LLMTurn
    {
        return new LLMTurn($text, new ArrayClass([new LLMToolCall($id, $name, ScriptedLLMClient::arguments($arguments))]));
    }

    /** @return array<string, mixed> */
    private function attributeValues(string $name): array
    {
        return ["name" => $name, "type" => 700, "lazyDestinationEntityName" => "", "lazyInverseRelationshipName" => "", "entityProperty" => ["objectID" => (int)$this->book->objectID->referenceObject]];
    }

    /** @throws Exception */
    private function storedConversation(): Conversation
    {
        return $this->makeContext()->fetch(Conversation::fetchRequest())->first ?? self::fail("The conversation was not stored");
    }

    /** @return ArrayClass<ToolCall> */
    private function storedCalls(Conversation $conversation): ArrayClass
    {
        return new ArrayClass($conversation->messages->map(fn(Message $message): Message => $message))->flatMap(fn(Message $message): ArrayClass => new ArrayClass($message->toolCalls->map(fn(ToolCall $toolCall): ToolCall => $toolCall)));
    }
}
