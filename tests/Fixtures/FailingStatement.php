<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

use PDOException;
use PDOStatement;

/**
 * Throws a PDOException with the defined error info when executed by PDO.
 */
class FailingStatement extends PDOStatement
{

    /** @var array{string, int, string} */
    public static array $error_info = ['HY000', 0, ''];

    protected function __construct()
    {
    }

    /**
     * @param array<mixed>|null $params
     * @return bool
     */
    public function execute(?array $params = null): bool
    {
        $e = new PDOException('SQLSTATE[' . self::$error_info[0] . ']: ' . self::$error_info[2]);
        $e->errorInfo = self::$error_info;
        throw $e;
    }

}
