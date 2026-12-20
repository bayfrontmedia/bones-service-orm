<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

class UniqueUsers extends Users
{

    /** @var array<string|array<string>> */
    protected array $unique_fields = [
        'email',
        [
            'tenant',
            'name'
        ]
    ];

}
