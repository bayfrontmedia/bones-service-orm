<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\Interfaces\QueryParserInterface;
use Bayfront\BonesService\Orm\Utilities\Parsers\FieldParser;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;
use PHPUnit\Framework\TestCase;

class ParsersTest extends TestCase
{

    public function testQueryParser(): void
    {

        $parser = new QueryParser([
            'fields' => 'id,name',
            'filter' => '[{"name":{"eq":"Alice"}}]',
            'search' => 'term',
            'sort' => '-name,id',
            'group' => 'name',
            'limit' => '10',
            'page' => '2',
            'aggregate' => [['count' => '*']],
            'pagination' => 'page'
        ]);

        $this->assertSame(['id', 'name'], $parser->getFields());
        $this->assertSame([['name' => ['eq' => 'Alice']]], $parser->getFilter());
        $this->assertSame('term', $parser->getSearch());
        $this->assertSame(['-name', 'id'], $parser->getSort());
        $this->assertSame(['name'], $parser->getGroup());
        $this->assertSame(10, $parser->getLimit());
        $this->assertSame(QueryParserInterface::PAGINATION_PAGE, $parser->getPaginationMethod());
        $this->assertSame(2, $parser->getPage());
        $this->assertSame([['count' => '*']], $parser->getAggregate());
        $this->assertSame('page', $parser->getPagination());

    }

    public function testQueryParserDefaults(): void
    {

        $parser = new QueryParser([]);

        $this->assertSame([], $parser->getFields());
        $this->assertSame([], $parser->getFilter());
        $this->assertSame('', $parser->getSearch());
        $this->assertNull($parser->getLimit());
        $this->assertSame(QueryParser::PAGINATION_PAGE, $parser->getPaginationMethod());
        $this->assertSame(1, $parser->getPage());
        $this->assertSame('', $parser->getPagination());

    }

    public function testQueryParserCursors(): void
    {
        $this->assertSame('abc', (new QueryParser(['before' => 'abc']))->getBeforeCursor());
        $this->assertSame('abc', (new QueryParser(['after' => 'abc']))->getAfterCursor());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function invalidQueryProvider(): array
    {
        return [
            'search' => [['search' => ['a']]],
            'limit' => [['limit' => -2]],
            'multiple pagination methods' => [['page' => 1, 'after' => 'a']],
            'page' => [['page' => 0]],
            'before' => [['before' => ['a']]],
            'after' => [['after' => ['a']]],
            'pagination' => [['pagination' => ['a']]]
        ];
    }

    /**
     * @dataProvider invalidQueryProvider
     * @param array<string, mixed> $query
     */
    public function testInvalidQuery(array $query): void
    {
        $this->expectException(InvalidRequestException::class);
        new QueryParser($query);
    }

    public function testFieldParser(): void
    {
        $this->assertSame(['id', 'name'], (new FieldParser(['fields' => 'id,name']))->getFields());
        $this->assertSame(['id'], (new FieldParser(['fields' => ['id']]))->getFields());
        $this->assertSame([], (new FieldParser([]))->getFields());
    }

}
