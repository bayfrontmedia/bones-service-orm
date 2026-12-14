<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\Bones\Application\Services\Events\EventService;
use Bayfront\Bones\Application\Services\Filters\FilterService;
use Bayfront\Bones\Bones;
use Bayfront\BonesService\Orm\OrmResource;
use Bayfront\BonesService\Orm\OrmService;
use Bayfront\Container\Container;
use Bayfront\Hooks\Hooks;
use Bayfront\SimplePdo\Db;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Creates an OrmService using an in-memory SQLite database.
 */
abstract class OrmTestCase extends TestCase
{

    protected OrmService $ormService;
    protected Hooks $hooks;

    protected function setUp(): void
    {

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, owner INTEGER NULL)');
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, meta TEXT NULL, tenant INTEGER NULL, deleted_at TEXT NULL)');
        $pdo->exec('CREATE TABLE items (id BLOB PRIMARY KEY, name TEXT NOT NULL, parent BLOB NULL, created_at TEXT NULL, deleted_at TEXT NULL)');

        $this->hooks = new Hooks();

        $this->ormService = new OrmService(new EventService($this->hooks), new FilterService($this->hooks), new Db($pdo), [
            'resource' => [
                'default_limit' => 100,
                'max_limit' => 500,
                'max_related_depth' => 3
            ]
        ]);

        $container = new Container();
        $container->set(OrmService::class, $this->ormService);

        Bones::$container = $container;

    }

    /**
     * Get integer primary key of resource.
     *
     * @param OrmResource $resource
     * @return int
     */
    protected function id(OrmResource $resource): int
    {
        $id = $resource->getPrimaryKey();
        $this->assertIsNumeric($id);
        return (int)$id;
    }

}
