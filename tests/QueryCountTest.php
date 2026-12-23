<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Models\OrmModel;
use Bayfront\BonesService\Orm\Tests\Fixtures\CountingStatement;
use Bayfront\BonesService\Orm\Tests\Fixtures\Items;
use Bayfront\BonesService\Orm\Tests\Fixtures\Tenants;
use Bayfront\BonesService\Orm\Tests\Fixtures\Users;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;
use Bayfront\SimplePdo\Query;
use Closure;
use PDO;

/**
 * The number of queries recorded by the Db instance equals the number of statements executed by PDO.
 */
class QueryCountTest extends OrmTestCase
{

    private Users $users;

    protected function setUp(): void
    {

        parent::setUp();

        $this->ormService->db->getCurrentConnection()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CountingStatement::class]);

        $this->users = new Users($this->ormService);

        (new Tenants($this->ormService))->create(['name' => 'Acme']);

        for ($i = 1; $i <= 5; $i++) {
            $this->users->create(['name' => 'User ' . $i, 'email' => 'user' . $i . '@example.com', 'tenant' => 1]);
        }

    }

    /**
     * Assert function executes the expected number of statements, and all are recorded.
     *
     * @param int $expected
     * @param Closure $function
     * @return void
     */
    private function assertQueries(int $expected, Closure $function): void
    {

        $executed = CountingStatement::$executed;
        $recorded = $this->ormService->db->getTotalQueries();

        $function();

        $this->assertSame($expected, CountingStatement::$executed - $executed, 'Executed');
        $this->assertSame($expected, $this->ormService->db->getTotalQueries() - $recorded, 'Recorded');

    }

    public function testResourceModel(): void
    {

        $this->assertQueries(4, fn() => $this->users->create(['name' => 'New', 'email' => 'new@example.com', 'tenant' => 1]));
        $this->assertQueries(1, fn() => $this->users->read(1));
        $this->assertQueries(1, fn() => $this->users->exists(1));
        $this->assertQueries(1, fn() => $this->users->getCount());
        $this->assertQueries(3, fn() => $this->users->update(1, ['name' => 'Updated']));
        $this->assertQueries(1, fn() => $this->users->list(new QueryParser(['fields' => 'name,tenant.name'])));
        $this->assertQueries(2, fn() => $this->users->delete(2)); // Soft delete
        $this->assertQueries(3, fn() => $this->users->restore(2));

    }

    public function testNewQuery(): void
    {

        // Queries built using newQuery are recorded without calling setQueryTime

        $this->assertQueries(1, fn() => $this->users->newQuery()->table('users')->select(['id'])->get());
        $this->assertQueries(1, fn() => $this->users->newQuery()->table('users')->aggregate('COUNT'));

    }

    public function testNewQueryWithoutTableName(): void
    {

        // A table is not required to be defined by the model, including in strict mode

        $model = new class($this->ormService) extends OrmModel {
        };

        Query::setStrictDefault(true);

        try {
            $this->assertQueries(1, fn() => $model->newQuery()->table('users')->select(['id'])->get());
        } finally {
            Query::setStrictDefault(false);
        }

    }

    public function testOrmCollection(): void
    {

        $collection = $this->users->list(new QueryParser([
            'limit' => 2,
            'pagination' => 'page',
            'aggregate' => [
                ['MAX' => 'id'],
                ['MIN' => 'id']
            ]
        ]));

        $this->assertQueries(1, fn() => $collection->getPagination());
        $this->assertQueries(2, fn() => $collection->getAggregate());

    }

    /**
     * Related fields, filter and sort => expected number of joins used to count.
     *
     * @return array<string, array{array<string, mixed>, int, int}>
     */
    public static function joinProvider(): array
    {

        $filter = fn(string $field, string $value): string => (string)json_encode([[$field => ['eq' => $value]]]);

        return [
            'no related fields' => [['fields' => 'name'], 0, 6],
            'selected' => [['fields' => 'name,tenant.name'], 0, 6],
            'selected and filtered' => [['fields' => 'name,tenant.name', 'filter' => $filter('tenant.name', 'Acme')], 1, 5],
            'filtered' => [['fields' => 'name', 'filter' => $filter('tenant.name', 'Acme')], 1, 5],
            'filtered nested' => [['fields' => 'name,tenant.name', 'filter' => $filter('tenant.owner.name', 'User 1')], 2, 5],
            'sorted' => [['fields' => 'name,tenant.name', 'sort' => '-tenant.name'], 1, 6],
            // Resources with a soft-deleted related resource are not listed
            'selected with soft deletes' => [['fields' => 'name,tenant.owner.name'], 2, 6],
            'searched' => [['fields' => 'name,tenant.name', 'search' => 'user'], 0, 6]
        ];

    }

    /**
     * Joins only used by the selected fields are not used to count or aggregate.
     *
     * @dataProvider joinProvider
     * @param array<string, mixed> $query
     * @param int $joins
     * @param int $total
     * @return void
     */
    public function testCollectionJoins(array $query, int $joins, int $total): void
    {

        (new Tenants($this->ormService))->update(1, ['owner' => 1]);

        $this->users->create(['name' => 'User 6', 'email' => 'user6@example.com']); // No tenant

        $collection = $this->users->list(new QueryParser($query + [
            'limit' => 2,
            'pagination' => 'page',
            'aggregate' => [
                ['COUNT' => 'id']
            ]
        ]));

        $this->assertCount(2, $collection->list());

        $results = $collection->getPagination()['results'];
        $this->assertIsArray($results);
        $this->assertSame($total, $results['total']);
        $this->assertSame($joins, substr_count(CountingStatement::$last_query, ' JOIN '));

        $this->assertEquals(['id' => ['COUNT' => $total]], $collection->getAggregate());
        $this->assertSame($joins, substr_count(CountingStatement::$last_query, ' JOIN '));

        // The total equals the number of resources which can be listed

        $this->assertCount($total, $this->users->list(new QueryParser($query))->list());

    }

    public function testCollectionTotalWithSoftDeletedRelated(): void
    {

        (new Tenants($this->ormService))->update(1, ['owner' => 1]);

        $this->users->create(['name' => 'User 6', 'email' => 'user6@example.com']); // No tenant
        $this->users->delete(1);

        $collection = $this->users->list(new QueryParser(['fields' => 'name,tenant.owner.name', 'pagination' => 'page']));

        $this->assertCount(1, $collection->list());

        $results = $collection->getPagination()['results'];
        $this->assertIsArray($results);
        $this->assertSame(1, $results['total']);

    }

    public function testTraits(): void
    {

        $this->users->delete(1);
        $this->users->delete(2);

        // Select trashed, then find and delete each

        $this->assertQueries(5, fn() => $this->users->purgeTrashed(time() + 60));

        $items = new Items($this->ormService);
        $items->create(['name' => 'Old', 'created_at' => '2000-01-01 00:00:00']);

        // Select prunable, then find and delete

        $this->assertQueries(3, fn() => $items->prune(time()));

    }

}
