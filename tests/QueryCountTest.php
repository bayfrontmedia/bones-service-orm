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
