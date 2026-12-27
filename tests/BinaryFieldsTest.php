<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\DoesNotExistException;
use Bayfront\BonesService\Orm\Tests\Fixtures\Items;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;

class BinaryFieldsTest extends OrmTestCase
{

    private Items $items;

    protected function setUp(): void
    {
        parent::setUp();
        $this->items = new Items($this->ormService);
    }

    public function testCreateAndRead(): void
    {

        $item = $this->items->create(['name' => 'First']);

        $id = $item->getPrimaryKey();

        $this->assertIsString($id);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id);
        $this->assertSame($id, $item->get('id'));
        $this->assertSame('First', $this->items->read($id)['name']);

    }

    public function testInvalidUuidDoesNotEmitWarning(): void
    {
        $this->expectException(DoesNotExistException::class);
        $this->items->read('not-a-uuid');
    }

    public function testUpdatedFieldsAreUuids(): void
    {

        $parent = $this->items->create(['name' => 'Parent']);
        $child = $this->items->create(['name' => 'Child']);

        $this->items->update($child->getPrimaryKey(), [
            'parent' => $parent->getPrimaryKey()
        ]);

        $this->assertSame(['parent' => $parent->getPrimaryKey()], $this->items->updated_fields);

    }

    public function testFilterRelatedBinaryField(): void
    {

        $parent = $this->items->create(['name' => 'Parent']);
        $this->items->create(['name' => 'Child', 'parent' => $parent->getPrimaryKey()]);
        $this->items->create(['name' => 'Other']);

        $list = $this->items->list(new QueryParser([
            'fields' => 'name',
            'filter' => json_encode([
                [
                    'parent.id' => [
                        'eq' => $parent->getPrimaryKey()
                    ]
                ]
            ])
        ]))->list();

        $this->assertSame([['name' => 'Child']], $list);

        $list = $this->items->list(new QueryParser([
            'fields' => 'name',
            'filter' => json_encode([
                [
                    'parent' => [
                        'eq' => $parent->getPrimaryKey()
                    ]
                ]
            ])
        ]))->list();

        $this->assertSame([['name' => 'Child']], $list);

    }

    /**
     * @param array<mixed> $filter
     * @return array<mixed>
     */
    private function listNames(array $filter): array
    {
        return array_column($this->items->list(new QueryParser([
            'fields' => 'name',
            'sort' => 'name',
            'filter' => $filter
        ]))->list(), 'name');
    }

    public function testFilterMultipleBinaryValues(): void
    {

        $a = '2c2c2c2c-2c2c-4c2c-ac2c-2c2c2c2c2c2c'; // Contains commas as binary
        $this->items->create(['id' => $a, 'name' => 'A']);
        $b = $this->items->create(['name' => 'B', 'parent' => $a])->getPrimaryKey();
        $this->assertIsString($b);
        $this->items->create(['name' => 'C']);

        foreach ([[$a, $b], $a . ',' . $b] as $ids) {
            $this->assertSame(['A', 'B'], $this->listNames([['id' => ['in' => $ids]]]));
            $this->assertSame(['C'], $this->listNames([['id' => ['!in' => $ids]]]));
            $this->assertSame(['A', 'B'], $this->listNames([['_or' => [['id' => ['in' => $ids]]]]]));
            $this->assertSame(['B'], $this->listNames([['parent.id' => ['in' => $ids]]]));
        }

        $this->assertSame(['A'], $this->listNames([['id' => ['in' => $a]]]));
        $this->assertSame(['A'], $this->listNames([['id' => ['in' => [$a, 'not-a-uuid']]]]));

    }

    public function testFilterNullBinaryValues(): void
    {

        $a = $this->items->create(['name' => 'A'])->getPrimaryKey();
        $this->items->create(['name' => 'B', 'parent' => $a]);

        foreach (['true', true] as $true) {
            $this->assertSame(['A'], $this->listNames([['parent' => ['null' => $true]]]));
            $this->assertSame(['B'], $this->listNames([['_and' => [['parent' => ['!null' => $true]]]]]));
        }

    }

    public function testSelfRelatedCursorField(): void
    {

        $parent = $this->items->create(['name' => 'Parent']);
        $this->items->create(['name' => 'Child', 'parent' => $parent->getPrimaryKey()]);

        $list = $this->items->list(new QueryParser([
            'fields' => 'name,parent.id',
            'filter' => json_encode([['name' => ['eq' => 'Child']]])
        ]))->list();

        $this->assertSame([['name' => 'Child', 'parent' => ['id' => $parent->getPrimaryKey()]]], $list);

    }

    public function testCursorPagination(): void
    {

        foreach (['A', 'B', 'C', 'D'] as $name) {
            $this->items->create(['name' => $name]);
        }

        $collection = $this->items->list(new QueryParser([
            'fields' => 'name',
            'limit' => 2,
            'pagination' => 'cursor'
        ]));

        $this->assertSame([['name' => 'A'], ['name' => 'B']], $collection->list());

        $pagination = $collection->getPagination();

        $this->assertIsArray($pagination['cursor']);
        $this->assertIsString($pagination['cursor']['last']);

        $next = $this->items->list(new QueryParser([
            'fields' => 'name',
            'limit' => 2,
            'after' => $pagination['cursor']['last']
        ]));

        $this->assertSame([['name' => 'C'], ['name' => 'D']], $next->list());

    }

    public function testPurgeTrashed(): void
    {

        $item = $this->items->create(['name' => 'First']);
        $this->items->create(['name' => 'Second']);

        $this->items->delete($item->getPrimaryKey());
        $this->items->purgeTrashed(time() + 60);

        $this->assertFalse($this->items->withTrashed()->exists($item->getPrimaryKey()));
        $this->assertSame(1, $this->items->withTrashed()->getCount());

    }

    public function testPrune(): void
    {

        $old = $this->items->create(['name' => 'Old', 'created_at' => '2000-01-01 00:00:00']);
        $this->items->create(['name' => 'New', 'created_at' => date('Y-m-d H:i:s')]);

        $this->items->prune(time() - 3600);

        $this->assertTrue($this->items->onlyTrashed()->exists($old->getPrimaryKey()));
        $this->assertSame(1, $this->items->getCount());

        $this->items->pruneQuietly(time() - 3600);

        $this->assertFalse($this->items->withTrashed()->exists($old->getPrimaryKey()));

    }

}
