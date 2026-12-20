<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Tests\Fixtures\LoggedItems;
use Bayfront\BonesService\Orm\Tests\Fixtures\LoggedTenants;
use Bayfront\BonesService\Orm\Tests\Fixtures\LoggedUsers;
use Bayfront\BonesService\Orm\Tests\Fixtures\ReadLog;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;

/**
 * Each resource returned by list() is filtered once through the onRead method of its own model.
 */
class OnReadTest extends OrmTestCase
{

    private LoggedUsers $users;

    protected function setUp(): void
    {

        parent::setUp();

        $this->users = new LoggedUsers($this->ormService);
        $tenants = new LoggedTenants($this->ormService);

        $tenant = $tenants->create(['name' => 'Acme']);
        $user = $this->users->create(['name' => 'Alice', 'email' => 'alice@example.com', 'tenant' => $this->id($tenant)]);
        $tenants->update($tenant->getPrimaryKey(), ['owner' => $this->id($user)]);

        ReadLog::$calls = [];

    }

    public function testRelatedField(): void
    {

        $list = $this->users->list(new QueryParser(['fields' => 'name,tenant.name']))->list();

        $this->assertSame([
            [
                'name' => 'Alice',
                'tenant' => [
                    'name' => 'Acme',
                    'read_by' => 'tenants'
                ],
                'read_by' => 'users'
            ]
        ], $list);

        $this->assertSame([
            [
                'model' => 'tenants',
                'fields' => ['name' => 'Acme']
            ],
            [
                'model' => 'users',
                'fields' => ['name' => 'Alice', 'tenant' => ['name' => 'Acme', 'read_by' => 'tenants']]
            ]
        ], ReadLog::calls());

    }

    public function testNestedRelatedField(): void
    {

        $list = $this->users->list(new QueryParser(['fields' => 'name,tenant.owner.name']))->list();

        $this->assertSame([
            [
                'name' => 'Alice',
                'tenant' => [
                    'owner' => [
                        'name' => 'Alice',
                        'read_by' => 'users'
                    ],
                    'read_by' => 'tenants'
                ],
                'read_by' => 'users'
            ]
        ], $list);

        // Nested resources are processed before the resource they belong to

        $this->assertSame(['users', 'tenants', 'users'], array_column(ReadLog::calls(), 'model'));
        $this->assertSame(['owner' => ['name' => 'Alice', 'read_by' => 'users']], ReadLog::calls()[1]['fields']);

    }

    public function testRelatedBinaryFieldsAreUuids(): void
    {

        $items = new LoggedItems($this->ormService);

        $parent = $items->create(['name' => 'Parent']);
        $items->create(['name' => 'Child', 'parent' => $parent->getPrimaryKey()]);

        ReadLog::$calls = [];

        $items->list(new QueryParser([
            'fields' => 'name,parent.id',
            'filter' => json_encode([['name' => ['eq' => 'Child']]])
        ]));

        $this->assertSame([
            'model' => 'items',
            'fields' => ['id' => $parent->getPrimaryKey()]
        ], ReadLog::calls()[0]);

    }

}
