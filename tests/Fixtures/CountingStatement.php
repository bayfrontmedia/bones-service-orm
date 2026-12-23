<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

use PDOStatement;

/**
 * Counts statements executed by PDO.
 */
class CountingStatement extends PDOStatement
{

    public static int $executed = 0;
    public static string $last_query = '';

    protected function __construct()
    {
    }

    /**
     * @param array<mixed>|null $params
     * @return bool
     */
    public function execute(?array $params = null): bool
    {
        self::$executed++;
        self::$last_query = $this->queryString;
        return parent::execute($params);
    }

}
