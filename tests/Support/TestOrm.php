<?php

namespace Bayfront\BonesService\Orm\Tests\Support;

use Bayfront\Bones\Application\Services\Events\EventService;
use Bayfront\Bones\Application\Services\Filters\FilterService;
use Bayfront\BonesService\Orm\OrmService;
use Bayfront\Hooks\Hooks;
use Bayfront\SimplePdo\Db;
use PDO;

/**
 * Creates an OrmService for tests.
 *
 * The SQLite connection is only used to build queries. Tests never execute them.
 */
class TestOrm
{

    /**
     * @param array $config
     * @return OrmService
     */
    public static function service(array $config = []): OrmService
    {
        return new OrmService(new EventService(new Hooks()), new FilterService(new Hooks()), new Db(new PDO('sqlite::memory:')), $config);
    }

}
