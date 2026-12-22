<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Bundles\ReorderPropertiesTransaction;
use App\Model\Attribute;
use App\Model\Entity;
use App\Model\Model;
use App\Model\Project;
use App\Tests\Support\SQLCoreDataTestCase;
use Exception;
use Sabatier\CoreData\AttributeType;

/**
 * Runs on the SQL store the application uses: the XML store hydrates a fetched entity without leaving its properties relationship a fault, so it never reached the path that lost the default values.
 */
final class ReorderPropertiesTransactionTest extends SQLCoreDataTestCase
{
    /**
     * Returns the entity as a request sees it: fetched by a context of its own, its properties not read yet.
     * @throws Exception
     */
    private function fetchEntity(Project $project, string $name): Entity
    {
        $context = $this->makeContext();
        /** @var Project $fetchedProject */
        $fetchedProject = $context->object($project->objectID);
        /** @var Model $model */
        $model = $fetchedProject->model;
        /** @var Entity */
        return $model->entitiesByName[$name] ?? self::fail("Entity $name was not found");
    }

    /**
     * @throws Exception
     */
    private function attributeNamed(Entity $entity, string $name): Attribute
    {
        /** @var Attribute */
        return $entity->attributes->first(fn(Attribute $attribute): bool => $attribute->name === $name) ?? self::fail("$entity->name.$name was not found");
    }

    /**
     * @throws Exception
     */
    public function testReorderingKeepsTheDefaultValues(): void
    {
        $project = $this->makeProject();
        $model = $project->model ?? self::fail("Project has no model");
        $entity = new Entity($this->context);
        $entity->name = "Book";
        $model->addEntitiesObject($entity);
        $title = $this->makeAttribute("title");
        $title->position = 0;
        $entity->addPropertiesObject($title);
        $isbn = $this->makeAttribute("isbn");
        $isbn->position = 1;
        $pages = $this->makeAttribute("pages");
        $pages->type = AttributeType::integer64;
        $pages->position = 2;
        $entity->addPropertiesObject($isbn);
        $entity->addPropertiesObject($pages);
        $this->context->save();
        $title->isDefaultValueBounded = true;
        $title->defaultValue = "Untitled";
        $pages->defaultValue = 100;
        $this->context->save();

        $book = $this->fetchEntity($project, "Book");
        new ReorderPropertiesTransaction($book, "attributes", 0, 1)->execute();
        $book->managedObjectContext->save();

        $book = $this->fetchEntity($project, "Book");
        self::assertSame(0, $this->attributeNamed($book, "isbn")->position);
        self::assertSame(1, $this->attributeNamed($book, "title")->position);
        self::assertSame(2, $this->attributeNamed($book, "pages")->position);
        self::assertSame("Untitled", $this->attributeNamed($book, "title")->defaultValue);
        self::assertEquals(100, $this->attributeNamed($book, "pages")->defaultValue);
    }
}
