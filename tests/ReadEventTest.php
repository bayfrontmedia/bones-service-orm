<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\DoesNotExistException;
use Bayfront\BonesService\Orm\Models\ResourceModel;
use Bayfront\BonesService\Orm\OrmResource;
use Bayfront\BonesService\Orm\Tests\Fixtures\Items;
use Bayfront\BonesService\Orm\Tests\Fixtures\NameCursorUsers;
use Bayfront\BonesService\Orm\Tests\Fixtures\Tenants;
use Bayfront\BonesService\Orm\Tests\Fixtures\Users;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;

/**
 * The orm.resource.read event is executed when resources are read or listed directly.
 */
class ReadEventTest extends OrmTestCase
{

    /**
     * @var array<int, array{model: ResourceModel, ids: array<mixed>, fields: array<string>}>
     */
    private array $events = [];

    private Users $users;

    protected function setUp(): void
    {

        parent::setUp();

        $this->users = new Users($this->ormService);

        $tenant = (new Tenants($this->ormService))->create(['name' => 'Acme']);

        foreach (['Alice', 'Bob', 'Carol'] as $name) {
            $this->users->create(['name' => $name, 'email' => strtolower($name) . '@example.com', 'tenant' => $this->id($tenant)]);
        }

        $this->hooks->addEvent('orm.resource.read', function (ResourceModel $model, array $ids, array $fields): void {
            $this->events[] = [
                'model' => $model,
                'ids' => $ids,
                'fields' => $fields
            ];
        });

    }

    /**
     * @return array<mixed>
     */
    private function ids(): array
    {
        return array_column($this->events, 'ids');
    }

    /**
     * @return array<mixed>
     */
    private function fields(): array
    {
        return array_column($this->events, 'fields');
    }

    public function testRead(): void
    {

        $this->users->read(2);

        $this->assertCount(1, $this->events);
        $this->assertSame($this->users, $this->events[0]['model']);
        $this->assertSame([[2]], $this->ids());

    }

    public function testReadFields(): void
    {

        $this->users->read(1, ['name', 'email']);
        $this->users->read(1);

        $this->assertSame([
            ['name', 'email'],
            ['id', 'name', 'email', 'meta', 'tenant']
        ], $this->fields());

    }

    public function testFindAndOrmResource(): void
    {

        $this->users->find(1);
        new OrmResource($this->users, 3);

        $this->assertSame([[1], [3]], $this->ids());

    }

    public function testReadNonexistentResource(): void
    {

        try {
            $this->users->read(99);
            $this->fail('Expected DoesNotExistException');
        } catch (DoesNotExistException) {
            $this->assertSame([], $this->events);
        }

    }

    public function testList(): void
    {

        $list = $this->users->list(new QueryParser([]))->list();

        $this->assertCount(3, $list);
        $this->assertCount(1, $this->events);
        $this->assertSame($this->users, $this->events[0]['model']);
        $this->assertEquals([[1, 2, 3]], $this->ids());

    }

    public function testListOnlyIncludesReturnedResources(): void
    {

        $this->users->list(new QueryParser([
            'filter' => json_encode([['name' => ['!eq' => 'Bob']]])
        ]));

        $this->users->list(new QueryParser(['limit' => 1, 'page' => 2, 'pagination' => 'page']));

        $this->assertEquals([[1, 3], [2]], $this->ids());

    }

    public function testListPrimaryKeyNotRequested(): void
    {

        // Cursor field is not the primary key

        $users = new NameCursorUsers($this->ormService);

        $list = $users->list(new QueryParser(['fields' => 'email,tenant.name']))->list();

        $this->assertSame(['email', 'tenant'], array_keys($list[0]));
        $this->assertEquals([[1, 2, 3]], $this->ids());

    }

    public function testListFields(): void
    {

        $users = new NameCursorUsers($this->ormService);

        $requests = [
            '' => ['id', 'name', 'email', 'meta', 'tenant'],
            'email' => ['email'],
            'email,id' => ['email', 'id'],
            'name,tenant.name' => ['name', 'tenant.name'],
            'tenant.name,tenant.owner.name' => ['tenant.name', 'tenant.owner.name'],
            'meta->color' => ['meta->color'],
            '*' => ['id', 'name', 'email', 'meta', 'tenant'],
            'name,*.*' => ['name', 'id', 'email', 'meta', 'tenant.id', 'tenant.name', 'tenant.owner']
        ];

        foreach ($requests as $fields => $expected) {

            $this->events = [];
            $users->list(new QueryParser($fields === '' ? [] : ['fields' => $fields]));

            $this->assertSame([$expected], $this->fields(), 'Fields: ' . $fields);

        }

    }

    public function testListNothingFound(): void
    {

        $this->users->list(new QueryParser([
            'filter' => json_encode([['name' => ['eq' => 'Nobody']]])
        ]));

        $this->assertSame([], $this->events);

    }

    public function testGroupedListDoesNotExecute(): void
    {

        $list = $this->users->list(new QueryParser(['fields' => 'tenant', 'group' => 'tenant']))->list();

        // Grouped results do not represent individual resources

        $this->assertSame([['tenant' => 1]], $list);
        $this->assertSame([], $this->events);

    }

    public function testRelatedResourcesAreNotIncluded(): void
    {

        $this->users->list(new QueryParser(['fields' => 'name,tenant.name']));

        $this->assertCount(1, $this->events);
        $this->assertSame($this->users, $this->events[0]['model']);

    }

    public function testInternalReadsDoNotExecute(): void
    {

        $this->users->update(1, ['name' => 'Alicia']);
        $this->users->replicate(2, ['email' => 'bob2@example.com']);
        $this->users->delete(3);
        $this->users->create(['name' => 'Dave', 'email' => 'dave@example.com']);

        $this->assertSame([], $this->events);

    }

    public function testBinaryPrimaryKeys(): void
    {

        $items = new Items($this->ormService);
        $item = $items->create(['name' => 'Item']);

        $this->events = [];

        $items->read($item->getPrimaryKey());
        $items->list(new QueryParser(['fields' => 'name']));

        $this->assertSame([[$item->getPrimaryKey()], [$item->getPrimaryKey()]], $this->ids());

    }

}
