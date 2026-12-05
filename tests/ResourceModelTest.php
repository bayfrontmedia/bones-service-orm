<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\DoesNotExistException;
use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\Tests\Support\Models\ProjectsModel;
use Bayfront\BonesService\Orm\Tests\Support\Models\TenantsModel;
use Bayfront\BonesService\Orm\Tests\Support\Models\UsersModel;
use Bayfront\BonesService\Orm\Tests\Support\StopQueryException;
use Bayfront\BonesService\Orm\Tests\Support\TestOrm;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;
use PHPUnit\Framework\TestCase;

/**
 * The test models capture the query in onReading and throw a StopQueryException,
 * so these tests never execute a query.
 */
class ResourceModelTest extends TestCase
{

    private function tenants(): TenantsModel
    {
        return new TenantsModel(TestOrm::service());
    }

    /**
     * Run a callable which is expected to throw a StopQueryException.
     *
     * @param callable $callback
     * @return void
     */
    private function stopQuery(callable $callback): void
    {

        try {
            $callback();
            $this->fail('StopQueryException was not thrown');
        } catch (StopQueryException) {
            // Expected
        }

    }

    public function testListFiltersCannotBypassReadScope(): void
    {

        $model = $this->tenants();

        $this->stopQuery(fn() => $model->list(new QueryParser([
            'filter' => [
                [
                    'name' => [
                        'eq' => 'A'
                    ],
                    '_or' => [
                        [
                            'name' => [
                                'eq' => 'B'
                            ]
                        ]
                    ]
                ]
            ]
        ])));

        $this->assertStringContainsString(' WHERE `tenants`.`deleted_at` IS NULL AND (`tenants`.`name` = ? OR (`tenants`.`name` = ?)) ORDER BY', $model->captured->getLastQuery());

    }

    public function testCountWithOnlyTrashed(): void
    {

        $model = $this->tenants();

        $this->stopQuery(fn() => $model->onlyTrashed()->getCount());

        $this->assertStringEndsWith(' WHERE `tenants`.`deleted_at` IS NOT NULL', $model->captured->getLastQuery());

    }

    public function testExistsWithOnlyTrashed(): void
    {

        $model = $this->tenants();

        $this->stopQuery(fn() => $model->onlyTrashed()->exists(1));

        $this->assertStringEndsWith(' WHERE `tenants`.`id` = ? AND `tenants`.`deleted_at` IS NOT NULL', $model->captured->getLastQuery());

    }

    public function testReadScopeIsResetAfterException(): void
    {

        $model = $this->tenants();

        $this->stopQuery(fn() => $model->withTrashed()->getCount());

        $this->assertStringNotContainsString('deleted_at', $model->captured->getLastQuery());

        $this->stopQuery(fn() => $model->getCount());

        $this->assertStringEndsWith(' WHERE `tenants`.`deleted_at` IS NULL', $model->captured->getLastQuery());

    }

    public function testReadScopeIsResetAfterInvalidRequest(): void
    {

        $model = $this->tenants();

        try {
            $model->withTrashed()->list(new QueryParser([
                'fields' => 'invalid'
            ]));
            $this->fail('InvalidRequestException was not thrown');
        } catch (InvalidRequestException) {
            // Expected
        }

        $this->stopQuery(fn() => $model->getCount());

        $this->assertStringEndsWith(' WHERE `tenants`.`deleted_at` IS NULL', $model->captured->getLastQuery());

    }

    public function testOnCompleteIsOnlyCalledOnSuccess(): void
    {

        $model = $this->tenants();

        $this->stopQuery(fn() => $model->getCount());
        $this->stopQuery(fn() => $model->exists(1));

        $this->assertSame(['getCount', 'exists'], $model->begun);
        $this->assertSame([], $model->completed);

    }

    public function testNestedActionsOnlyCallOuterHooks(): void
    {

        $model = $this->tenants();

        // update() calls find(), which calls read()

        $this->stopQuery(fn() => $model->update(1, []));

        $this->assertSame(['update'], $model->begun);

    }

    public function testReadSelectsAllReadableFields(): void
    {

        $model = new UsersModel(TestOrm::service());

        $this->stopQuery(fn() => $model->read(1));

        $this->assertSame('SELECT `users`.`id`, `users`.`name`, `users`.`email`, `users`.`meta`, `users`.`tenant`, `users`.`created_at` FROM `users` WHERE `users`.`id` = ?', $model->captured->getLastQuery());

    }

    public function testReadRejectsInvalidField(): void
    {

        $this->expectException(InvalidRequestException::class);

        (new UsersModel(TestOrm::service()))->read(1, ['password']);

    }

    public function testRelatedModelIsCached(): void
    {

        $model = new UsersModel(TestOrm::service());

        $this->assertSame($model->getRelatedModel('tenant'), $model->getRelatedModel('tenant'));
        $this->assertInstanceOf(TenantsModel::class, $model->getRelatedModel('tenant'));

    }

    public function testScopeIsAppliedToReads(): void
    {

        $model = new ProjectsModel(TestOrm::service());

        $this->stopQuery(fn() => $model->getCount());
        $this->assertStringEndsWith(' WHERE `projects`.`tenant_id` = ?', $model->captured->getLastQuery());

        $this->stopQuery(fn() => $model->read(1));
        $this->assertStringEndsWith(' WHERE `projects`.`id` = ? AND `projects`.`tenant_id` = ?', $model->captured->getLastQuery());
        $this->assertSame([1, 7], $model->captured->getLastParameters());

        $this->stopQuery(fn() => $model->list(new QueryParser([])));
        $this->assertStringContainsString(' WHERE `projects`.`tenant_id` = ? ORDER BY', $model->captured->getLastQuery());

    }

    public function testUpsertCannotOverwriteResourceOutsideScope(): void
    {

        $service = TestOrm::service();

        // This test executes queries using an in-memory SQLite database

        $service->db->getCurrentConnection()->exec('CREATE TABLE projects (id INTEGER PRIMARY KEY, name TEXT UNIQUE, tenant_id INTEGER)');
        $service->db->getCurrentConnection()->exec("INSERT INTO projects VALUES (1, 'Other tenant', 8)");

        $model = new ProjectsModel($service);
        $model->stop_reading = false;

        try {
            $model->upsert([
                'name' => 'Other tenant',
                'tenant_id' => 7
            ]);
            $this->fail('DoesNotExistException was not thrown');
        } catch (DoesNotExistException) {
            // Expected
        }

        $this->assertSame([[
            'id' => 1,
            'name' => 'Other tenant',
            'tenant_id' => 8
        ]], $service->db->select('SELECT * FROM projects'));

    }

    public function testSoftDeleteField(): void
    {
        $this->assertSame('deleted_at', $this->tenants()->getSoftDeleteField());
        $this->assertNull((new UsersModel(TestOrm::service()))->getSoftDeleteField());
    }

}
