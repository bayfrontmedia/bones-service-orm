<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

class LoggedItems extends Items
{

    /** @var array<string, string> */
    protected array $related_fields = [
        'parent' => LoggedItems::class
    ];

    /**
     * @param array<mixed> $fields
     * @return array<mixed>
     */
    protected function onRead(array $fields): array
    {
        return ReadLog::record('items', $fields);
    }

}
