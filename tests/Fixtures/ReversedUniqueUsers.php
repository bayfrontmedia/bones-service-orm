<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

class ReversedUniqueUsers extends Users
{

    /** @var array<string|array<string>> */
    protected array $unique_fields = [
        [
            'tenant',
            'name'
        ],
        'email'
    ];

}
