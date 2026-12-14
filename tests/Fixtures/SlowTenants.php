<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

use RuntimeException;

/**
 * Tenants whose hooks can be delayed, or throw.
 */
class SlowTenants extends Tenants
{

    public static int $begin_delay = 0; // Microseconds
    public static int $read_delay = 0;
    public static int $complete_delay = 0;
    public static bool $begin_throws = false;

    public static function reset(): void
    {
        self::$begin_delay = 0;
        self::$read_delay = 0;
        self::$complete_delay = 0;
        self::$begin_throws = false;
    }

    protected function onBegin(string $function): void
    {

        if (self::$begin_throws) {
            throw new RuntimeException('onBegin');
        }

        usleep(self::$begin_delay);

    }

    /**
     * @param array<mixed> $fields
     * @return array<mixed>
     */
    protected function onRead(array $fields): array
    {
        usleep(self::$read_delay);
        return $fields;
    }

    protected function onComplete(string $function): void
    {
        usleep(self::$complete_delay);
    }

}
