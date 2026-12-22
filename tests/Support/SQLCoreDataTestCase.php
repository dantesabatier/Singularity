<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Exception;
use Override;
use PDO;
use PDOException;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\PersistentStoreCoordinator;
use Sabatier\CoreData\PersistentStoreType;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\UUID;

/** Runs on the SQL store the application uses, for what the XML store does not reproduce or cannot hold, such as the role of a message. */
abstract class SQLCoreDataTestCase extends CoreDataTestCase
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

    /** Returns a context that has read nothing yet, as the next request would find the store. */
    protected function makeContext(?PersistentStoreCoordinator $coordinator = null): ManagedObjectContext
    {
        $context = new ManagedObjectContext();
        $context->persistentStoreCoordinator = $coordinator ?? $this->context->persistentStoreCoordinator;
        return $context;
    }
}
