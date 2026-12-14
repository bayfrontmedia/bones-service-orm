<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\AlreadyExistsException;
use Bayfront\BonesService\Orm\Tests\Fixtures\ReversedUniqueUsers;
use Bayfront\BonesService\Orm\Tests\Fixtures\Tenants;
use Bayfront\BonesService\Orm\Tests\Fixtures\UniqueItems;
use Bayfront\BonesService\Orm\Tests\Fixtures\UniqueUsers;
use Closure;

/**
 * Unique fields are checked on create and update.
 */
class UniqueFieldsTest extends OrmTestCase
{

    private UniqueUsers $users;

    protected function setUp(): void
    {

        parent::setUp();

        $this->users = new UniqueUsers($this->ormService);

        $tenants = new Tenants($this->ormService);
        $tenants->create(['name' => 'Acme']);
        $tenants->create(['name' => 'Beta']);

        $this->users->create(['name' => 'Alice', 'email' => 'alice@example.com', 'tenant' => 1]);
        $this->users->create(['name' => 'Bob', 'email' => 'bob@example.com', 'tenant' => 1]);

    }

    /**
     * Get exception message thrown by function, or null if none was thrown.
     *
     * @param Closure $function
     * @return string|null
     */
    private function alreadyExists(Closure $function): ?string
    {

        try {
            $function();
        } catch (AlreadyExistsException $e) {
            return $e->getMessage();
        }

        return null;

    }

    public function testCreate(): void
    {

        $this->assertSame('Unable to create resource: Unique field (email) already exists', $this->alreadyExists(fn() => $this->users->create([
            'name' => 'Carol', 'email' => 'alice@example.com', 'tenant' => 2
        ])));

        $this->assertSame('Unable to create resource: Unique fields (tenant, name) already exists', $this->alreadyExists(fn() => $this->users->create([
            'name' => 'Alice', 'email' => 'carol@example.com', 'tenant' => 1
        ])));

        // Unique fields in a different tenant

        $this->assertNull($this->alreadyExists(fn() => $this->users->create([
            'name' => 'Alice', 'email' => 'carol@example.com', 'tenant' => 2
        ])));

    }

    public function testCreateConflictOrder(): void
    {

        $fields = ['name' => 'Alice', 'email' => 'alice@example.com', 'tenant' => 1];

        $this->assertSame('Unable to create resource: Unique field (email) already exists', $this->alreadyExists(fn() => $this->users->create($fields)));

        $reversed = new ReversedUniqueUsers($this->ormService);

        $this->assertSame('Unable to create resource: Unique fields (tenant, name) already exists', $this->alreadyExists(fn() => $reversed->create($fields)));

    }

    public function testCreateNullValues(): void
    {

        // Composite unique fields are only checked when all fields exist and are not null

        $this->assertNull($this->alreadyExists(fn() => $this->users->create([
            'name' => 'Alice', 'email' => 'carol@example.com'
        ])));

        $this->assertNull($this->alreadyExists(fn() => $this->users->create([
            'name' => 'Alice', 'email' => 'dave@example.com', 'tenant' => null
        ])));

    }

    public function testUpdate(): void
    {

        // Not compared to itself

        $this->assertNull($this->alreadyExists(fn() => $this->users->update(1, [
            'name' => 'Alice', 'email' => 'alice@example.com'
        ])));

        $this->assertSame('Unable to update resource: Unique field (email) already exists', $this->alreadyExists(fn() => $this->users->update(1, [
            'email' => 'bob@example.com'
        ])));

        // Composite unique fields are completed with existing values

        $this->assertSame('Unable to update resource: Unique fields (tenant, name) already exists', $this->alreadyExists(fn() => $this->users->update(1, [
            'name' => 'Bob'
        ])));

        $this->assertNull($this->alreadyExists(fn() => $this->users->update(1, [
            'name' => 'Bob', 'tenant' => 2
        ])));

        // Composite unique fields are not checked when any value is null

        $this->assertNull($this->alreadyExists(fn() => $this->users->update(2, [
            'name' => 'Bob', 'tenant' => null
        ])));

    }

    public function testUpdateConflictOrder(): void
    {

        $this->users->create(['name' => 'Carol', 'email' => 'carol@example.com', 'tenant' => 2]);

        $fields = ['name' => 'Alice', 'email' => 'alice@example.com', 'tenant' => 1];

        $this->assertSame('Unable to update resource: Unique field (email) already exists', $this->alreadyExists(fn() => $this->users->update(3, $fields)));

        $reversed = new ReversedUniqueUsers($this->ormService);

        $this->assertSame('Unable to update resource: Unique fields (tenant, name) already exists', $this->alreadyExists(fn() => $reversed->update(3, $fields)));

    }

    public function testBinaryFields(): void
    {

        $items = new UniqueItems($this->ormService);

        $parent = $items->create(['name' => 'Parent']);
        $child = $items->create(['name' => 'Child', 'parent' => $parent->getPrimaryKey()]);

        $this->assertSame('Unable to create resource: Unique field (id) already exists', $this->alreadyExists(fn() => $items->create([
            'id' => $parent->getPrimaryKey(), 'name' => 'Copy'
        ])));

        $this->assertSame('Unable to create resource: Unique fields (parent, name) already exists', $this->alreadyExists(fn() => $items->create([
            'name' => 'Child', 'parent' => $parent->getPrimaryKey()
        ])));

        $other = $items->create(['name' => 'Other', 'parent' => $parent->getPrimaryKey()]);

        $this->assertSame('Unable to update resource: Unique fields (parent, name) already exists', $this->alreadyExists(fn() => $items->update($other->getPrimaryKey(), [
            'name' => 'Child'
        ])));

        // Not compared to itself (binary primary key)

        $this->assertNull($this->alreadyExists(fn() => $items->update($child->getPrimaryKey(), [
            'name' => 'Child', 'parent' => $parent->getPrimaryKey()
        ])));

    }

    /**
     * Count queries executed by function.
     *
     * @param Closure $function
     * @return int
     */
    private function countQueries(Closure $function): int
    {
        $start = $this->ormService->db->getTotalQueries();
        $function();
        return $this->ormService->db->getTotalQueries() - $start;
    }

    public function testSingleQuery(): void
    {

        // Related field check, unique fields check, insert, read

        $this->assertSame(4, $this->countQueries(fn() => $this->users->create([
            'name' => 'Carol', 'email' => 'carol@example.com', 'tenant' => 2
        ])));

        // Read previous, related field check, unique fields check, update, read

        $this->assertSame(5, $this->countQueries(fn() => $this->users->update(3, [
            'name' => 'Caroline', 'email' => 'caroline@example.com', 'tenant' => 1
        ])));

    }

}
