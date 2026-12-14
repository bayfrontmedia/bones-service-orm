<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\AlreadyExistsException;
use Bayfront\BonesService\Orm\Exceptions\DoesNotExistException;
use Bayfront\BonesService\Orm\Exceptions\InvalidFieldException;
use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\OrmResource;
use Bayfront\BonesService\Orm\Tests\Fixtures\Tenants;
use Bayfront\BonesService\Orm\Tests\Fixtures\Users;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;

class ResourceModelTest extends OrmTestCase
{

    private Users $users;
    private Tenants $tenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new Users($this->ormService);
        $this->tenants = new Tenants($this->ormService);
    }

    /**
     * @param string $name
     * @param int|null $tenant
     * @return OrmResource
     */
    private function createUser(string $name, ?int $tenant = null): OrmResource
    {

        $fields = [
            'name' => $name,
            'email' => strtolower($name) . '@example.com'
        ];

        if ($tenant !== null) {
            $fields['tenant'] = $tenant;
        }

        return $this->users->create($fields);

    }

    /**
     * @param array<string, mixed> $query
     * @return array<mixed>
     */
    private function listUsers(array $query): array
    {
        return $this->users->list(new QueryParser($query))->list();
    }

    /**
     * @param array<mixed> $list
     * @return array<mixed>
     */
    private function names(array $list): array
    {
        return array_column($list, 'name');
    }

    public function testCreateReadUpdateDelete(): void
    {

        $user = $this->createUser('Alice');

        $this->assertSame('Alice', $user->get('name'));
        $this->assertTrue($this->users->exists($user->getPrimaryKey()));
        $this->assertSame(1, $this->users->getCount());

        $updated = $this->users->update($user->getPrimaryKey(), [
            'name' => 'Alicia'
        ]);

        $this->assertSame('Alicia', $updated->get('name'));
        $this->assertSame(['name' => 'Alicia'], $this->users->read($user->getPrimaryKey(), ['name']));

        $this->assertTrue($this->users->delete($user->getPrimaryKey()));
        $this->assertFalse($this->users->exists($user->getPrimaryKey()));
        $this->assertFalse($this->users->delete($user->getPrimaryKey()));

    }

    public function testGetRelatedFields(): void
    {
        $this->assertSame(['tenant' => Tenants::class], $this->users->getRelatedFields());
    }

    public function testUniqueFields(): void
    {

        $this->createUser('Alice');

        $this->expectException(AlreadyExistsException::class);
        $this->createUser('Alice');

    }

    public function testInvalidField(): void
    {
        $this->expectException(InvalidFieldException::class);
        $this->users->create(['name' => 'Alice', 'email' => 'alice@example.com', 'invalid' => true]);
    }

    public function testJsonFieldSelect(): void
    {

        $this->users->create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'meta' => [
                'city' => 'Sarasota'
            ]
        ]);

        $list = $this->listUsers(['fields' => 'name,meta->city']);

        $this->assertSame([
            [
                'name' => 'Alice',
                'meta' => [
                    'city' => 'Sarasota'
                ]
            ]
        ], $list);

    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function invalidJsonFieldProvider(): array
    {
        return [
            'space' => ['meta->city FROM users'],
            'quote' => ["meta->city') OR ('1"],
            'comment' => ['meta->city#'],
            'empty key' => ['meta->'],
            'unreadable column' => ['deleted_at->x'],
            'related' => [['tenant.name->x FROM users']]
        ];
    }

    /**
     * @dataProvider invalidJsonFieldProvider
     * @param string|array<string> $fields
     */
    public function testJsonFieldSelectIsValidated(string|array $fields): void
    {

        $this->createUser('Alice');

        $this->expectException(InvalidRequestException::class);
        $this->listUsers(['fields' => $fields]);

    }

    public function testFailedUpsertDoesNotLeaveUpsertMode(): void
    {

        $this->createUser('Alice');

        try {
            $this->users->upsert(['name' => 'Missing email']);
        } catch (InvalidFieldException) {
            // Expected
        }

        $this->expectException(AlreadyExistsException::class);
        $this->createUser('Alice');

    }

    public function testFailedQueryResetsTrashedFilters(): void
    {

        $user = $this->createUser('Alice');
        $this->users->delete($user->getPrimaryKey());

        try {
            $this->users->withTrashed()->read(999);
        } catch (DoesNotExistException) {
            // Expected
        }

        $this->expectException(DoesNotExistException::class);
        $this->users->read($user->getPrimaryKey());

    }

    public function testFailedQueryResetsBegin(): void
    {

        try {
            $this->users->read(999);
        } catch (DoesNotExistException) {
            // Expected
        }

        $this->assertSame(0, $this->users->completed);

        $this->users->getCount();

        $this->assertSame(1, $this->users->completed);

    }

    public function testOnlyTrashedCountAndExists(): void
    {

        $alice = $this->createUser('Alice');
        $this->createUser('Bob');
        $this->users->delete($alice->getPrimaryKey());

        $this->assertSame(1, $this->users->getCount());
        $this->assertSame(1, $this->users->onlyTrashed()->getCount());
        $this->assertSame(2, $this->users->withTrashed()->getCount());
        $this->assertTrue($this->users->onlyTrashed()->exists($alice->getPrimaryKey()));
        $this->assertFalse($this->users->exists($alice->getPrimaryKey()));

    }

    public function testRestoreAndHardDelete(): void
    {

        $user = $this->createUser('Alice');
        $this->users->delete($user->getPrimaryKey());

        $restored = $this->users->restore($user->getPrimaryKey());
        $this->assertSame('Alice', $restored->get('name'));

        $this->assertTrue($this->users->hardDelete($user->getPrimaryKey()));
        $this->assertFalse($this->users->withTrashed()->exists($user->getPrimaryKey()));

    }

    public function testPurgeTrashed(): void
    {

        $user = $this->createUser('Alice');
        $this->createUser('Bob');
        $this->users->delete($user->getPrimaryKey());

        $this->users->purgeTrashed(time() + 60);

        $this->assertSame(1, $this->users->withTrashed()->getCount());

    }

    public function testListFiltersAndSort(): void
    {

        $this->createUser('Alice');
        $this->createUser('Bob');
        $this->createUser('Carol');

        $this->assertSame(['Carol', 'Bob', 'Alice'], $this->names($this->listUsers([
            'fields' => 'name',
            'sort' => '-name'
        ])));

        $this->assertSame(['Alice', 'Carol'], $this->names($this->listUsers([
            'fields' => 'name',
            'filter' => json_encode([
                [
                    'name' => [
                        'eq' => 'Alice'
                    ],
                    '_or' => [
                        [
                            'name' => [
                                'eq' => 'Carol'
                            ]
                        ]
                    ]
                ]
            ])
        ])));

        $this->assertSame(['Bob'], $this->names($this->listUsers([
            'fields' => 'name',
            'search' => 'BO'
        ])));

    }

    public function testListRelatedFields(): void
    {

        $acme = $this->tenants->create(['name' => 'Acme']);
        $globex = $this->tenants->create(['name' => 'Globex']);

        $alice = $this->createUser('Alice', $this->id($acme));
        $this->createUser('Bob', $this->id($globex));

        $this->tenants->update($acme->getPrimaryKey(), ['owner' => $this->id($alice)]);

        $filter = json_encode([
            [
                'tenant.name' => [
                    'eq' => 'Acme'
                ]
            ]
        ]);

        $this->assertSame([
            [
                'name' => 'Alice',
                'tenant' => [
                    'name' => 'Acme'
                ]
            ]
        ], $this->listUsers([
            'fields' => 'name,tenant.name',
            'filter' => $filter
        ]));

        $this->assertSame(['Bob', 'Alice'], $this->names($this->listUsers([
            'fields' => 'name',
            'sort' => '-tenant.name'
        ])));

        // Nested filter

        $this->assertSame(['Alice'], $this->names($this->listUsers([
            'fields' => 'name',
            'filter' => json_encode([
                [
                    'tenant.owner.name' => [
                        'eq' => 'Alice'
                    ]
                ]
            ])
        ])));

        // Nested filter within a group

        $this->assertSame(['Alice'], $this->names($this->listUsers([
            'fields' => 'name',
            'filter' => json_encode([
                [
                    '_and' => [
                        [
                            'tenant.owner.name' => [
                                'eq' => 'Alice'
                            ]
                        ]
                    ]
                ]
            ])
        ])));

    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function invalidListProvider(): array
    {
        return [
            'field' => [['fields' => 'invalid']],
            'related field' => [['fields' => 'tenant.invalid']],
            'filter field' => [['filter' => json_encode([['invalid' => ['eq' => 1]]])]],
            'related filter field' => [['filter' => json_encode([['tenant.invalid' => ['eq' => 1]]])]],
            'filter not in a list' => [['filter' => json_encode(['tenant.name' => ['eq' => 1]])]],
            'filter operator' => [['filter' => json_encode([['name' => ['invalid' => 1]]])]],
            'sort field' => [['sort' => 'invalid']],
            'related sort field' => [['sort' => 'tenant.invalid']],
            'related depth' => [['sort' => 'tenant.owner.tenant.name']],
            'group field' => [['group' => 'invalid']],
            'limit' => [['limit' => 501]],
            'field format' => [['fields' => [['name']]]],
            'sort format' => [['sort' => [['name']]]],
            'group format' => [['group' => [['name']]]],
            'filter group format' => [['filter' => json_encode([['_or' => 'name']])]],
            'cursor' => [['after' => '!invalid!']]
        ];
    }

    /**
     * @dataProvider invalidListProvider
     * @param array<string, mixed> $query
     */
    public function testInvalidList(array $query): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->listUsers($query);
    }

    public function testListFieldOrderAndCursorField(): void
    {

        $acme = $this->tenants->create(['name' => 'Acme']);
        $this->createUser('Alice', $this->id($acme));

        // Related fields keep the requested position, and the cursor field is removed when not requested

        $this->assertSame([['tenant' => ['name' => 'Acme', 'id' => 1], 'name' => 'Alice']], $this->listUsers([
            'fields' => 'tenant.name,tenant.id,name'
        ]));

        // Cursor field is kept when requested

        $this->assertSame([['name' => 'Alice', 'id' => 1]], $this->listUsers([
            'fields' => 'name,id'
        ]));

        // All readable fields are returned when none are requested

        $this->assertSame([['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com', 'meta' => null, 'tenant' => 1]], $this->listUsers([]));

    }

    public function testFailedListDoesNotAffectNextList(): void
    {

        $acme = $this->tenants->create(['name' => 'Acme']);
        $this->createUser('Alice', $this->id($acme));

        try {
            $this->listUsers(['fields' => 'tenant.name,invalid']);
        } catch (InvalidRequestException) {
            // Expected
        }

        $this->assertSame([['name' => 'Alice', 'tenant' => ['name' => 'Acme']]], $this->listUsers([
            'fields' => 'name,tenant.name'
        ]));

    }

    public function testPagePagination(): void
    {

        foreach (['Alice', 'Bob', 'Carol', 'Dave', 'Eve'] as $name) {
            $this->createUser($name);
        }

        $collection = $this->users->list(new QueryParser([
            'fields' => 'name',
            'limit' => 2,
            'page' => 2,
            'pagination' => 'page'
        ]));

        $this->assertSame(['Carol', 'Dave'], $this->names($collection->list()));
        $this->assertEquals([
            'results' => [
                'current' => 2,
                'total' => 5,
                'from' => 3,
                'to' => 4
            ],
            'page' => [
                'size' => 2,
                'current' => 2,
                'previous' => 1,
                'next' => 3,
                'total' => 3
            ]
        ], $collection->getPagination());

    }

    public function testCursorPaginationWithoutCursorField(): void
    {

        foreach (['Alice', 'Bob', 'Carol', 'Dave'] as $name) {
            $this->createUser($name);
        }

        $collection = $this->users->list(new QueryParser([
            'fields' => 'name',
            'limit' => 2,
            'pagination' => 'cursor'
        ]));

        $this->assertSame([['name' => 'Alice'], ['name' => 'Bob']], $collection->list());

        $pagination = $collection->getPagination();

        $this->assertIsArray($pagination['cursor']);
        $this->assertIsString($pagination['cursor']['last']);

        $next = $this->users->list(new QueryParser([
            'fields' => 'name',
            'limit' => 2,
            'after' => $pagination['cursor']['last']
        ]));

        $this->assertSame(['Carol', 'Dave'], $this->names($next->list()));

    }

    public function testAggregate(): void
    {

        $this->createUser('Alice');
        $this->createUser('Bob');

        $collection = $this->users->list(new QueryParser([
            'aggregate' => json_encode([
                ['count' => '*'],
                ['max' => 'id']
            ])
        ]));

        $this->assertEquals(['*' => ['COUNT' => 2], 'id' => ['MAX' => 2]], $collection->getAggregate());

    }

    public function testReplicate(): void
    {

        $user = $this->createUser('Alice');

        $copy = $this->users->replicate($user->getPrimaryKey(), [
            'email' => 'copy@example.com'
        ]);

        $this->assertSame('Alice', $copy->get('name'));
        $this->assertNotEquals($user->getPrimaryKey(), $copy->getPrimaryKey());

    }

    public function testRelatedFieldMustExist(): void
    {
        $this->expectException(DoesNotExistException::class);
        $this->createUser('Alice', 999);
    }

    public function testFind(): void
    {

        $user = $this->createUser('Alice');
        $resource = $this->users->find($user->getPrimaryKey());

        $this->assertSame(Users::class, $resource->getModelClassName());
        $this->assertEquals((object)['id' => $resource->getPrimaryKey(), 'name' => 'Alice', 'email' => 'alice@example.com', 'meta' => null, 'tenant' => null], $resource->asObject());
        $this->assertSame('Alice', $resource->read()['name']);

        $this->expectException(DoesNotExistException::class);
        $this->users->find(999);

    }

    public function testReadInvalidField(): void
    {

        $user = $this->createUser('Alice');

        $this->expectException(InvalidRequestException::class);
        $this->users->read($user->getPrimaryKey(), ['invalid']);

    }

}
