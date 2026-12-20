<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

class LoggedUsers extends Users
{

    /** @var array<string, string> */
    protected array $related_fields = [
        'tenant' => LoggedTenants::class
    ];

    /**
     * @param array<mixed> $fields
     * @return array<mixed>
     */
    protected function onRead(array $fields): array
    {
        return ReadLog::record('users', $fields);
    }

}
