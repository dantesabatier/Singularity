<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Bundles\ReorderPropertiesTransaction;
use App\Model\Attribute;
use App\Model\Entity;
use App\Model\Model;
use App\Model\Project;
use App\Tests\Support\CoreDataTestCase;
use Exception;
use Override;
use PDO;
use PDOException;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\PersistentStoreCoordinator;
use Sabatier\CoreData\PersistentStoreType;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\UUID;

/**
 * Runs on the SQL store the application uses: the XML store hydrates a fetched entity without leaving its properties relationship a fault, so it never reached the path that lost the default values.
 */
final class ReorderPropertiesTransactionTest extends CoreDataTestCase
{
    /** @var string A database of this test's own, so two runs at the same time never drop each other's. */
    private string $schemaName;
    private PDO $pdo;

    /**
     * @throws Exception
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        try {
            $this->pdo = new PDO("mysql:host=127.0.0.1", "root", null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (PDOException $exception) {
            self::markTestSkipped("MariaDB is not reachable on 127.0.0.1: {$exception->getMessage()}");
        }
        $this->schemaName = "singularity_test_" . new UUID()->uuidString;
        $this->context = $this->makeContext(new PersistentStoreCoordinator(new ManagedObjectModel(URL::fileURL(dirname(__DIR__, 2) . "/Resources/Singularity.mom"))));
        $this->context->persistentStoreCoordinator?->addPersistentStoreWithType(PersistentStoreType::sql, null, new URL("sql://$this->schemaName"));
    }

    #[Override]
    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec("DROP DATABASE IF EXISTS `$this->schemaName`");
        }
        parent::tearDown();
    }

    private function makeContext(PersistentStoreCoordinator $coordinator): ManagedObjectContext
    {
        $context = new ManagedObjectContext();
        $context->persistentStoreCoordinator = $coordinator;
        return $context;
    }

    /**
     * Returns the entity as a request sees it: fetched by a context of its own, its properties not read yet.
     * @throws Exception
     */
    private function fetchEntity(Project $project, string $name): Entity
    {
        $context = $this->makeContext($this->context->persistentStoreCoordinator ?? self::fail("The context has no coordinator"));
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
