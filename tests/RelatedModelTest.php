<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\Bones\Application\Services\Events\EventService;
use Bayfront\Bones\Application\Services\Filters\FilterService;
use Bayfront\Bones\Bones;
use Bayfront\BonesService\Orm\Exceptions\UnexpectedException;
use Bayfront\BonesService\Orm\Models\ResourceModel;
use Bayfront\BonesService\Orm\OrmService;
use Bayfront\BonesService\Orm\Tests\Fixtures\Tenants;
use Bayfront\BonesService\Orm\Tests\Fixtures\UnmakeableRelatedUsers;
use Bayfront\BonesService\Orm\Tests\Fixtures\Users;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;
use Bayfront\Container\Container;
use Bayfront\Hooks\Hooks;
use Bayfront\SimplePdo\Db;
use PDO;
use ReflectionProperty;

class RelatedModelTest extends OrmTestCase
{

    public function testRelatedModelSharesOrmService(): void
    {

        // The container holds a different OrmService

        $hooks = new Hooks();
        $other = new OrmService(new EventService($hooks), new FilterService($hooks), new Db(new PDO('sqlite::memory:'), 'other'), []);

        $container = new Container();
        $container->set(OrmService::class, $other);
        Bones::$container = $container;

        $users = new Users($this->ormService);
        $users->list(new QueryParser(['fields' => 'name,tenant.name']));

        $instances = (new ReflectionProperty(ResourceModel::class, 'resource_instances'))->getValue($users);

        $this->assertIsArray($instances);
        $this->assertInstanceOf(Tenants::class, $instances[Tenants::class]);
        $this->assertSame($this->ormService, $instances[Tenants::class]->ormService);

    }

    public function testUnableToMakeRelatedModelKeepsPreviousException(): void
    {

        $users = new UnmakeableRelatedUsers($this->ormService);

        try {
            $users->list(new QueryParser(['fields' => 'name,tenant.name']));
            $this->fail('Expected UnexpectedException');
        } catch (UnexpectedException $e) {
            $this->assertStringContainsString('Unable to get related model', $e->getMessage());
            $this->assertNotNull($e->getPrevious());
        }

    }

}
