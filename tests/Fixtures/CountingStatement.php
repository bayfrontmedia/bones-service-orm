<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

use PDOStatement;

/**
 * Counts statements executed by PDO.
 */
class CountingStatement extends PDOStatement
{

    public static int $executed = 0;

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
        return parent::execute($params);
    }

}
