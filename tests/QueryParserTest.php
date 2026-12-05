<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;
use PHPUnit\Framework\TestCase;

class QueryParserTest extends TestCase
{

    public function testLimitMustBeNumeric(): void
    {
        $this->expectException(InvalidRequestException::class);
        new QueryParser(['limit' => 'abc']);
    }

    public function testLimitCannotBeLessThanMinusOne(): void
    {
        $this->expectException(InvalidRequestException::class);
        new QueryParser(['limit' => '-2']);
    }

    public function testCursorMustBeString(): void
    {
        $this->expectException(InvalidRequestException::class);
        new QueryParser(['after' => ['x']]);
    }

    public function testOnlyOnePaginationMethod(): void
    {
        $this->expectException(InvalidRequestException::class);
        new QueryParser(['page' => 2, 'after' => 'x']);
    }

    public function testParsesQuery(): void
    {

        $parser = new QueryParser([
            'fields' => 'id,name',
            'filter' => '[{"name":{"eq":"x"}}]',
            'limit' => '25',
            'after' => 'abc'
        ]);

        $this->assertSame(['id', 'name'], $parser->getFields());
        $this->assertSame([['name' => ['eq' => 'x']]], $parser->getFilter());
        $this->assertSame(25, $parser->getLimit());
        $this->assertSame(QueryParser::PAGINATION_AFTER, $parser->getPaginationMethod());
        $this->assertSame('abc', $parser->getAfterCursor());

    }

}
