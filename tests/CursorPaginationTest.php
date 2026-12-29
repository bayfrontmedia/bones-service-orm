<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\OrmCollection;
use Bayfront\BonesService\Orm\Tests\Fixtures\NameCursorUsers;
use Bayfront\BonesService\Orm\Tests\Fixtures\Users;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;

class CursorPaginationTest extends OrmTestCase
{

    private Users $users;

    protected function setUp(): void
    {

        parent::setUp();

        $this->users = new Users($this->ormService);

        // Names are not in the same order as the ID's

        foreach (['Eve', 'Dave', 'Carol', 'Bob', 'Alice'] as $name) {
            $this->users->create(['name' => $name, 'email' => strtolower($name) . '@example.com']);
        }

    }

    /**
     * @param array<string, mixed> $query
     * @param Users|null $model
     * @return OrmCollection
     */
    private function page(array $query, ?Users $model = null): OrmCollection
    {
        return ($model ?? $this->users)->list(new QueryParser($query + ['pagination' => 'cursor', 'limit' => 2]));
    }

    /**
     * @param OrmCollection $collection
     * @return array<mixed>
     */
    private function ids(OrmCollection $collection): array
    {
        return array_column($collection->list(), 'id');
    }

    private function cursor(OrmCollection $collection, string $key): string
    {
        $cursor = $collection->getPagination()['cursor'];
        $this->assertIsArray($cursor);
        $this->assertIsString($cursor[$key]);
        return $cursor[$key];
    }

    private function hasMore(OrmCollection $collection): bool
    {
        $results = $collection->getPagination()['results'];
        $this->assertIsArray($results);
        $this->assertSame($collection->getCount(), $results['current']);
        $this->assertIsBool($results['has_more']);
        return $results['has_more'];
    }

    /**
     * @return array<string, array{array<string, string>, array<array<int>>}>
     */
    public static function sortProvider(): array
    {
        return [
            'default' => [[], [[1, 2], [3, 4], [5]]],
            'ascending' => [['sort' => 'id'], [[1, 2], [3, 4], [5]]],
            'ascending prefix' => [['sort' => '+id'], [[1, 2], [3, 4], [5]]],
            'descending' => [['sort' => '-id'], [[5, 4], [3, 2], [1]]]
        ];
    }

    /**
     * @dataProvider sortProvider
     * @param array<string, string> $sort
     * @param array<array<int>> $pages
     */
    public function testNextAndPreviousPages(array $sort, array $pages): void
    {

        $first = $this->page($sort);
        $this->assertSame($pages[0], $this->ids($first));
        $this->assertTrue($this->hasMore($first));

        $second = $this->page($sort + ['after' => $this->cursor($first, 'last')]);
        $this->assertSame($pages[1], $this->ids($second));
        $this->assertTrue($this->hasMore($second));

        $third = $this->page($sort + ['after' => $this->cursor($second, 'last')]);
        $this->assertSame($pages[2], $this->ids($third));
        $this->assertFalse($this->hasMore($third));

        // The previous page is the closest to the cursor, in the same order

        $previous = $this->page($sort + ['before' => $this->cursor($third, 'first')]);
        $this->assertSame($pages[1], $this->ids($previous));
        $this->assertTrue($this->hasMore($previous));

        $previous = $this->page($sort + ['before' => $this->cursor($previous, 'first')]);
        $this->assertSame($pages[0], $this->ids($previous));
        $this->assertFalse($this->hasMore($previous));

        $none = $this->page($sort + ['before' => $this->cursor($previous, 'first')]);
        $this->assertSame([], $this->ids($none));
        $this->assertFalse($this->hasMore($none));
        $this->assertSame(['first' => null, 'last' => null], $none->getPagination()['cursor']);

    }

    public function testHasMoreWithExactLimit(): void
    {
        $this->assertFalse($this->hasMore($this->page(['limit' => 5])));
        $this->assertTrue($this->hasMore($this->page(['limit' => 4])));
    }

    public function testNoLimit(): void
    {

        $parser = new QueryParser(['pagination' => 'cursor', 'sort' => '-id', 'before' => base64_encode('2'), 'limit' => 1]);
        $collection = $this->users->list($parser, true);

        $this->assertSame([5, 4, 3], $this->ids($collection));
        $this->assertFalse($this->hasMore($collection));

    }

    public function testFilter(): void
    {

        $query = ['sort' => '-id', 'filter' => json_encode([['id' => ['!eq' => 4]]])];

        $first = $this->page($query);
        $this->assertSame([5, 3], $this->ids($first));

        $next = $this->page($query + ['after' => $this->cursor($first, 'last')]);
        $this->assertSame([2, 1], $this->ids($next));
        $this->assertFalse($this->hasMore($next));

    }

    public function testCursorFieldIsNotPrimaryKey(): void
    {

        $users = new NameCursorUsers($this->ormService);

        // Sorted by the cursor field by default

        $first = $this->page([], $users);
        $this->assertSame(['Alice', 'Bob'], array_column($first->list(), 'name'));

        $next = $this->page(['after' => $this->cursor($first, 'last')], $users);
        $this->assertSame(['Carol', 'Dave'], array_column($next->list(), 'name'));

        $this->expectException(InvalidRequestException::class);
        $this->page(['sort' => 'id'], $users);

    }

    public function testExtraResourceIsNotRead(): void
    {

        $read = [];

        $this->hooks->addEvent('orm.resource.read', function ($model, array $ids) use (&$read): void {
            $read = $ids;
        });

        $this->page(['sort' => '-id']);

        $this->assertEquals([5, 4], $read);

    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidSortProvider(): array
    {
        return [
            'first page' => [['sort' => 'name']],
            'after' => [['sort' => 'name', 'after' => base64_encode('2')]],
            'before' => [['sort' => '-name', 'before' => base64_encode('2')]],
            'multiple' => [['sort' => 'id,name']],
            'related' => [['sort' => 'tenant.id']],
            'format' => [['sort' => [['id']]]],
            'pagination not requested' => [['sort' => 'name', 'after' => base64_encode('2'), 'pagination' => '']]
        ];
    }

    /**
     * @dataProvider invalidSortProvider
     * @param array<string, mixed> $query
     */
    public function testInvalidSort(array $query): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->page($query);
    }

    public function testPagePaginationSort(): void
    {
        $collection = $this->page(['pagination' => 'page', 'sort' => 'name', 'page' => 2]);
        $this->assertSame([3, 2], $this->ids($collection));
    }

}
