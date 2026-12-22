<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\LLM\ProjectToolExecutor;
use App\Model\Attribute;
use App\Model\Entity;
use App\Model\Model;
use App\Model\Project;
use App\Model\Property;
use App\Model\Relationship;
use App\Tests\Support\ScriptedLLMClient;
use App\Tests\Support\SQLCoreDataTestCase;
use Exception;
use Override;
use PHPUnit\Framework\Attributes\Test;
use Sabatier\CoreData\ManagedObject;
use Sabatier\Service\AccessPolicy;
use Sabatier\Service\Application;
use Sabatier\Service\LLM\LLMToolCall;
use Sabatier\Service\LLM\LLMToolExecutionResult;
use Sabatier\Service\PublicAccessPolicy;

/** Covers what the Assistant may write: the design of the project it was opened in, and nothing of another one however the call names it. */
final class ProjectToolExecutorTest extends SQLCoreDataTestCase
{
    /** @var array<string, int> The object IDs the calls refer to, by the placeholder that stands for each. */
    private array $identifiers;
    private ProjectToolExecutor $executor;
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
        $own = $this->makeProject();
        $other = $this->makeProject();
        $other->name = "Library";
        $ownModel = $own->model ?? self::fail("Project has no model");
        $otherModel = $other->model ?? self::fail("Project has no model");
        $book = $this->makeEntity($ownModel, "Book");
        $loan = $this->makeEntity($otherModel, "Loan");
        $this->context->save();
        $this->identifiers = [
            "own project" => $this->identifier($own),
            "other project" => $this->identifier($other),
            "own model" => $this->identifier($ownModel),
            "other model" => $this->identifier($otherModel),
            "own entity" => $this->identifier($book),
            "other entity" => $this->identifier($loan),
            "own attribute" => $this->identifier($book->attributes->first ?? self::fail("Book has no attribute")),
            "other attribute" => $this->identifier($loan->attributes->first ?? self::fail("Loan has no attribute")),
        ];
        $this->executor = new ProjectToolExecutor($this->context, $this->identifiers["own project"]);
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

    /** The calls share one store, since none may change it.
     * @throws Exception
     */
    #[Test]
    public function aWriteOutsideTheProjectIsRefusedAndChangesNothing(): void
    {
        $before = $this->otherProject();
        foreach (self::callsThatLeaveTheProject() as $case => [$name, $arguments, $reason]) {
            $result = $this->execute($name, $arguments);
            $this->assertTrue($result->isError, $case);
            $this->assertStringContainsString($reason, $result->text, $case);
            $this->assertSame($before, $this->otherProject(), $case);
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    private static function callsThatLeaveTheProject(): iterable
    {
        $outside = "reaches outside the project";
        $attribute = ["name" => "stolen", "type" => 700, "lazyDestinationEntityName" => "", "lazyInverseRelationshipName" => ""];
        yield "another project's row" => ["update", ["entityName" => "Entity", "objectID" => "other entity", "values" => ["name" => "Stolen"]], $outside];
        yield "another project's row deleted" => ["delete", ["entityName" => "Entity", "objectID" => "other entity"], $outside];
        yield "another project" => ["update", ["entityName" => "Project", "objectID" => "other project", "values" => ["name" => "Stolen"]], $outside];
        yield "a new row linked to another project" => ["create", ["entityName" => "Attribute", "values" => [...$attribute, "entityProperty" => ["objectID" => "other entity"]]], $outside];
        yield "a row of another project nested in one of this" => ["update", ["entityName" => "Model", "objectID" => "own model", "values" => ["entities" => [["objectID" => "own entity"], ["objectID" => "other entity", "name" => "Stolen"]]]], $outside];
        yield "a row of another project two levels down" => ["update", ["entityName" => "Model", "objectID" => "own model", "values" => ["entities" => [["objectID" => "own entity", "properties" => [["entityName" => "Attribute", "objectID" => "other attribute", "name" => "stolen"]]]]]], $outside];
        yield "a row named by a sibling of its entity" => ["update", ["entityName" => "Entity", "objectID" => "own entity", "values" => ["properties" => [["entityName" => "Relationship", "objectID" => "other attribute", "name" => "stolen"]]]], "is not a row of Relationship"];
        yield "a foreign key instead of the relationship" => ["update", ["entityName" => "Entity", "objectID" => "own entity", "values" => ["modelID" => "other model"]], $outside];
        yield "an entity the relationship does not hold" => ["update", ["entityName" => "Entity", "objectID" => "own entity", "values" => ["properties" => [["entityName" => "Entity", "objectID" => "other entity", "name" => "Stolen"]]]], "does not hold"];
        yield "saving another project" => ["save_project", ["objectID" => "other project"], $outside];
        yield "generating the classes of another project" => ["generate_subclasses", ["objectID" => "other project"], $outside];
        yield "deleting its own project" => ["delete", ["entityName" => "Project", "objectID" => "own project"], "cannot be deleted"];
        yield "creating a project" => ["create", ["entityName" => "Project", "values" => ["name" => "New"]], "cannot create projects"];
        yield "moving the folder of its own project" => ["update", ["entityName" => "Project", "objectID" => "own project", "values" => ["url" => "file:///C:/Windows"]], "folder of a project"];
        yield "a conversation" => ["create", ["entityName" => "Conversation", "values" => ["title" => "Forged"]], "not part of the design"];
        yield "a conversation nested in its own project" => ["update", ["entityName" => "Project", "objectID" => "own project", "values" => ["conversations" => []]], "not part of the design"];
    }

    /** @throws Exception */
    #[Test]
    public function theDesignOfItsOwnProjectIsWritten(): void
    {
        $this->assertWritten("update", ["entityName" => "Entity", "objectID" => "own entity", "values" => ["name" => "Volume"]]);
        $this->assertWritten("create", ["entityName" => "Attribute", "values" => ["name" => "isbn", "type" => 700, "lazyDestinationEntityName" => "", "lazyInverseRelationshipName" => "", "entityProperty" => ["objectID" => "own entity"]]]);
        $this->assertWritten("delete", ["entityName" => "Attribute", "objectID" => "own attribute"]);
        $entity = $this->makeContext()->fetch(Entity::fetchRequest())->first(fn(Entity $entity): bool => $this->identifier($entity) === $this->identifiers["own entity"]);
        $this->assertSame("Volume", $entity?->name);
        $this->assertSame(["isbn"], $entity->attributes->map(fn(Attribute $attribute): string => $attribute->name)->array);
    }

    /** The agent may create a row in one call and link it in the next.
     * @throws Exception
     */
    #[Test]
    public function aRowThatBelongsToNoProjectYetCanBeLinked(): void
    {
        $this->assertWritten("create", ["entityName" => "Attribute", "values" => ["name" => "isbn", "type" => 700, "lazyDestinationEntityName" => "", "lazyInverseRelationshipName" => ""]]);
        $this->assertWritten("create", ["entityName" => "Relationship", "values" => ["name" => "loans", "lazyDestinationEntityName" => "Book", "lazyInverseRelationshipName" => ""]]);
        $this->makeContext()->fetch(Property::fetchRequest())->forEach(function (Property $property): void {
            $this->identifiers[$property->name] = $this->identifier($property);
        });
        $this->assertWritten("update", ["entityName" => "Attribute", "objectID" => $this->identifiers["isbn"], "values" => ["entityProperty" => ["objectID" => "own entity"]]]);
        $this->assertWritten("update", ["entityName" => "Relationship", "objectID" => $this->identifiers["loans"], "values" => ["entityProperty" => ["objectID" => "own entity"]]]);
    }

    /** A row is sent back as it was fetched, with everything a fetch adds to it.
     * @throws Exception
     */
    #[Test]
    public function aRowSentBackAsItWasFetchedIsAccepted(): void
    {
        $fetched = $this->execute("fetch", ["entityName" => "Entity", "predicate" => ["format" => "%K = %d", "arguments" => ["objectID", "own entity"]]]);
        $this->assertFalse($fetched->isError, $fetched->text);
        $row = json_decode($fetched->text, true);
        $row = $row["objects"][0] ?? $row["results"][0] ?? $row[0] ?? self::fail("Unexpected fetch result: $fetched->text");
        $this->assertWritten("update", ["entityName" => "Entity", "objectID" => "own entity", "values" => $row]);
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws Exception
     */
    private function assertWritten(string $name, array $arguments): void
    {
        $result = $this->execute($name, $arguments);
        $this->assertFalse($result->isError, $result->text);
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws Exception
     */
    private function execute(string $name, array $arguments): LLMToolExecutionResult
    {
        array_walk_recursive($arguments, function (mixed &$value): void {
            $value = is_string($value) ? $this->identifiers[$value] ?? $value : $value;
        });
        return $this->executor->execute(new LLMToolCall("call", $name, ScriptedLLMClient::arguments($arguments)));
    }

    /**
     * Returns everything a call could have changed in the other project, read by a context of its own.
     * @return array<string, mixed>
     * @throws Exception
     */
    private function otherProject(): array
    {
        $context = $this->makeContext();
        $project = $context->fetch(Project::fetchRequest())->first(fn(Project $project): bool => $this->identifier($project) === $this->identifiers["other project"]);
        $entity = $project?->model?->entities->map(fn(Entity $entity): Entity => $entity)->first;
        return [
            "projects" => $context->fetch(Project::fetchRequest())->count,
            "models" => $context->fetch(Model::fetchRequest())->count,
            "attributes" => $context->fetch(Attribute::fetchRequest())->count,
            "relationships" => $context->fetch(Relationship::fetchRequest())->count,
            "project" => $project?->name,
            "entity" => $entity?->name,
            "entities" => $project?->model?->entities->count,
            "names" => $entity?->attributes->map(fn(Attribute $attribute): string => $attribute->name)->array,
        ];
    }

    private function identifier(ManagedObject $object): int
    {
        return (int)$object->objectID->referenceObject;
    }
}
