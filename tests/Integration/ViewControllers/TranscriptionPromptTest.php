<?php

declare(strict_types=1);

namespace App\Tests\Integration\ViewControllers;

use App\Model\Entity;
use App\Model\Project;
use App\Model\Relationship;
use App\Tests\Support\CoreDataTestCase;
use App\ViewControllers\EditorController;
use Exception;
use ReflectionClass;
use ReflectionProperty;
use Sabatier\Foundation\ArrayClass;

/**
 * Covers the names that travel with a dictation. The selected entity's attributes come last because Whisper reads only the end of a prompt that is too long.
 */
final class TranscriptionPromptTest extends CoreDataTestCase
{
    /** @throws Exception */
    private function prompt(Project $project, ?Entity $selectedEntity = null): string
    {
        $controller = new ReflectionClass(EditorController::class)->newInstanceWithoutConstructor();
        new ReflectionProperty(EditorController::class, "project")->setRawValue($controller, $project);
        new ReflectionProperty(EditorController::class, "selections")->setRawValue($controller, new ArrayClass($selectedEntity ? [$selectedEntity] : []));
        return new ReflectionProperty(EditorController::class, "transcriptionPrompt")->getValue($controller);
    }

    /** @throws Exception */
    public function testAnEmptyModelHasNoNamesToSend(): void
    {
        self::assertSame("", $this->prompt($this->makeProject()));
    }

    /** @throws Exception */
    public function testWithNothingSelectedOnlyTheEntitiesTravel(): void
    {
        $project = $this->makeProject();
        $this->makeEntity($project->model ?? self::fail("Project has no model"), "Book");
        $this->context->save();
        self::assertSame("Entities: Book.", $this->prompt($project));
    }

    /** @throws Exception */
    public function testTheSelectedEntityAddsItsPropertiesAfterTheEntities(): void
    {
        $project = $this->makeProject();
        $book = $this->makeEntity($project->model ?? self::fail("Project has no model"), "Book", "isbn");
        $relationship = new Relationship($this->context);
        $relationship->name = "author";
        $relationship->lazyDestinationEntityName = "Book";
        $relationship->lazyInverseRelationshipName = "";
        $book->addPropertiesObject($relationship);
        $this->context->save();
        self::assertSame("Entities: Book. Relationships of Book: author. Attributes of Book: isbn.", $this->prompt($project, $book));
    }

    /** @throws Exception */
    public function testALongPromptLosesItsBeginningAtAWholeName(): void
    {
        $project = $this->makeProject();
        $model = $project->model ?? self::fail("Project has no model");
        foreach (range(100, 149) as $number) {
            $this->makeEntity($model, "WarehouseMovement$number");
        }
        $book = $this->makeEntity($model, "Book", "isbn");
        $this->context->save();
        $prompt = $this->prompt($project, $book);
        self::assertLessThanOrEqual(800, mb_strlen($prompt));
        self::assertMatchesRegularExpression("/^(WarehouseMovement\\d{3}|Book)[,.] /", $prompt);
        self::assertStringEndsWith("Attributes of Book: isbn.", $prompt);
    }
}
