<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

/**
 * Records onRead calls of the Logged* models.
 */
class ReadLog
{

    /**
     * @var array<int, array{model: string, fields: array<mixed>}>
     */
    public static array $calls = [];

    /**
     * Get recorded calls.
     *
     * @return array<int, array{model: string, fields: array<mixed>}>
     */
    public static function calls(): array
    {
        return self::$calls;
    }

    /**
     * @param string $model
     * @param array<mixed> $fields
     * @return array<mixed>
     */
    public static function record(string $model, array $fields): array
    {
        self::$calls[] = [
            'model' => $model,
            'fields' => $fields
        ];

        $fields['read_by'] = $model;

        return $fields;
    }

}
