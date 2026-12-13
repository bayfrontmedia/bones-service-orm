<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

class LoggedTenants extends Tenants
{

    /** @var array<string, string> */
    protected array $related_fields = [
        'owner' => LoggedUsers::class
    ];

    /**
     * @param array<mixed> $fields
     * @return array<mixed>
     */
    protected function onRead(array $fields): array
    {
        return ReadLog::record('tenants', $fields);
    }

}
