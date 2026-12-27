<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\Exceptions\OrmServiceException;
use Bayfront\BonesService\Orm\Exceptions\UnexpectedException;
use Bayfront\BonesService\Orm\Tests\Fixtures\FailingStatement;
use Bayfront\BonesService\Orm\Tests\Fixtures\Users;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Filters which cannot be queried, and errors returned by the database.
 */
class ListErrorTest extends OrmTestCase
{

    private Users $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new Users($this->ormService);
        $this->users->create(['name' => 'Alice', 'email' => 'alice@example.com']);
        $this->users->create(['name' => 'Bob', 'email' => 'bob@example.com']);
    }

    /**
     * @param array<mixed> $filter
     * @return array<mixed>
     */
    private function listNames(array $filter): array
    {
        return array_column($this->users->list(new QueryParser(['fields' => 'name', 'filter' => $filter]))->list(), 'name');
    }

    /**
     * @return array<string, array{array{string, int, string}, class-string<OrmServiceException>}>
     */
    public static function databaseErrorProvider(): array
    {
        return [
            'incorrect datetime' => [['HY000', 1525, 'Incorrect DATETIME value'], InvalidRequestException::class],
            'character set' => [['HY000', 3854, 'Cannot convert string'], InvalidRequestException::class],
            'collation' => [['HY000', 3988, 'Conversion from collation impossible'], InvalidRequestException::class],
            'data exception' => [['22007', 1292, 'Incorrect datetime value'], InvalidRequestException::class],
            'connection' => [['HY000', 2006, 'MySQL server has gone away'], UnexpectedException::class],
            'deadlock' => [['40001', 1213, 'Deadlock found'], UnexpectedException::class],
            'unknown column' => [['42S22', 1054, 'Unknown column'], UnexpectedException::class],
            'syntax' => [['42000', 1064, 'Syntax error'], UnexpectedException::class]
        ];
    }

    /**
     * @dataProvider databaseErrorProvider
     * @param array{string, int, string} $error_info
     * @param class-string<OrmServiceException> $expected
     */
    public function testDatabaseError(array $error_info, string $expected): void
    {

        $pdo = $this->ormService->db->getCurrentConnection();

        FailingStatement::$error_info = $error_info;
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FailingStatement::class]);

        try {
            $this->listNames([['name' => ['eq' => 'Alice']]]);
            $this->fail('Exception was not thrown');
        } catch (OrmServiceException $e) {
            $this->assertSame($expected, $e::class);
            $this->assertInstanceOf(PDOException::class, $e->getPrevious());
            $this->assertStringNotContainsString($error_info[2], $e->getMessage());
        }

        // The model can still be used

        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);

        $this->assertSame(['Alice'], $this->listNames([['name' => ['eq' => 'Alice']]]));

    }

    /**
     * @return array<string, array{array<mixed>}>
     */
    public static function invalidFilterProvider(): array
    {

        $valid = ['name' => ['eq' => 'Alice']];

        return [
            'empty group' => [[['_and' => []]]],
            'empty group after condition' => [[$valid, ['_or' => []]]],
            'empty nested group' => [[['_or' => [['_and' => []]]]]],
            'empty nested group with condition' => [[['_or' => [$valid, ['_and' => []]]]]],
            'group with empty definition' => [[['_or' => [['name' => []]]]]],
            'group with empty filter' => [[['_or' => [[]]]]],
            'array in' => [[['name' => ['in' => [['Alice']]]]]],
            'array not in' => [[['name' => ['!in' => ['Bob', ['Alice']]]]]],
            'array in group' => [[['_or' => [['name' => ['in' => [['Alice']]]]]]]],
            'array in nested group' => [[['_or' => [['_and' => [['name' => ['in' => [['Alice']]]]]]]]]],
            'null in' => [[['name' => ['in' => ['Alice', null]]]]]
        ];
    }

    /**
     * @dataProvider invalidFilterProvider
     * @param array<mixed> $filter
     */
    public function testInvalidFilter(array $filter): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->listNames($filter);
    }

    public function testValidFilter(): void
    {

        $alice = ['name' => ['eq' => 'Alice']];
        $bob = ['name' => ['eq' => 'Bob']];

        $this->assertSame(['Alice', 'Bob'], $this->listNames([]));
        $this->assertSame(['Alice'], $this->listNames([['name' => ['in' => ['Alice', 'Carol']]]]));
        $this->assertSame(['Bob'], $this->listNames([['name' => ['!in' => 'Alice,Carol']]]));
        $this->assertSame(['Alice', 'Bob'], $this->listNames([['_and' => [$alice]], ['_or' => [$bob]]]));
        $this->assertSame(['Alice', 'Bob'], $this->listNames([['_and' => [['_or' => [$alice, $bob]]]]]));

    }

}
