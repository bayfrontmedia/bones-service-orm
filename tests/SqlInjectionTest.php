<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\DoesNotExistException;
use Bayfront\BonesService\Orm\OrmCollection;
use Bayfront\BonesService\Orm\Tests\Fixtures\Accounts;
use Bayfront\BonesService\Orm\Tests\Fixtures\Tenants;
use Bayfront\BonesService\Orm\Tests\Fixtures\Users;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;
use Bayfront\SimplePdo\Query;

/**
 * Values supplied by the request are always bound as parameters,
 * and never added to the query as MySQL functions.
 */
class SqlInjectionTest extends OrmTestCase
{

    private Accounts $accounts;

    protected function setUp(): void
    {

        parent::setUp();

        $pdo = $this->ormService->db->getCurrentConnection();

        $pdo->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY, name TEXT NOT NULL, secret TEXT NOT NULL)');
        $pdo->exec("INSERT INTO accounts (id, name, secret) VALUES (1, 'alice', 'al%'), (2, 'bob', '2'), (3, 'carol', 'zz')");

        $this->accounts = new Accounts($this->ormService);

    }

    /**
     * @param OrmCollection $collection
     * @return array<mixed>
     */
    private function names(OrmCollection $collection): array
    {
        return array_column($collection->list(), 'name');
    }

    public function testFilterValue(): void
    {

        // Evaluated as SQL, this would match the resource whose id equals its secret (bob)

        $this->assertSame([], $this->names($this->accounts->list(new QueryParser([
            'filter' => [['id' => ['eq' => 'ROUND(secret)']]]
        ]))));

        $this->assertSame([], $this->names($this->accounts->list(new QueryParser([
            'filter' => [['id' => ['in' => 'ROUND(secret)']]]
        ]))));

        // Nested conditions

        $this->assertSame([], $this->names($this->accounts->list(new QueryParser([
            'filter' => [['_or' => [['id' => ['eq' => 'ROUND(secret)']], ['name' => ['eq' => 'nobody']]]]]
        ]))));

        // Values are still compared

        $this->assertSame(['bob'], $this->names($this->accounts->list(new QueryParser([
            'filter' => [['id' => ['eq' => 2]]]
        ]))));

    }

    public function testRelatedFilterValue(): void
    {

        $users = new Users($this->ormService);
        $tenants = new Tenants($this->ormService);

        $owner = $users->create(['name' => 'Owner', 'email' => 'owner@example.com']);
        $tenant = $tenants->create(['name' => (string)$this->id($owner), 'owner' => $this->id($owner)]);
        $users->create(['name' => 'User', 'email' => 'user@example.com', 'tenant' => $this->id($tenant)]);

        // Evaluated as SQL, this would match the tenant whose name equals its owner

        $this->assertSame([], $users->list(new QueryParser([
            'fields' => 'name',
            'filter' => [['tenant.name' => ['eq' => 'ABS(owner)']]]
        ]))->list());

    }

    public function testSearch(): void
    {

        // Evaluated as SQL, this would match names LIKE their secret (alice)

        $this->assertSame([], $this->names($this->accounts->list(new QueryParser([
            'search' => "MAX(secret, '')"
        ]))));

        $this->assertSame(['alice'], $this->names($this->accounts->list(new QueryParser([
            'search' => 'LIC'
        ]))));

    }

    public function testCursor(): void
    {

        // Evaluated as SQL, this would only match names greater than their secret (alice, bob)

        $this->assertSame(['alice', 'bob', 'carol'], $this->names($this->accounts->list(new QueryParser([
            'after' => base64_encode("MAX(secret, '')")
        ]))));

        $this->assertSame(['carol'], $this->names($this->accounts->list(new QueryParser([
            'after' => base64_encode('bob')
        ]))));

    }

    public function testPrimaryKey(): void
    {

        // Evaluated as SQL, these would match the first resource

        $this->assertFalse($this->accounts->exists('ROUND(id)'));

        try {
            $this->accounts->read('ROUND(id)');
            $this->fail('Resource was read');
        } catch (DoesNotExistException) {
        }

        $this->expectException(DoesNotExistException::class);

        $this->accounts->find('ROUND(id)');

    }

    public function testStrictModeIsRestored(): void
    {

        Query::setStrictDefault(true);

        try {

            $this->assertSame(['bob'], $this->names($this->accounts->list(new QueryParser([
                'filter' => [['name' => ['eq' => 'bob']]]
            ]))));

            $this->assertTrue($this->accounts->exists(2));

        } finally {
            Query::setStrictDefault(false);
        }

        $query = $this->accounts->newQuery()->table('accounts');
        $this->assertFalse($query->isStrict());

    }

}
