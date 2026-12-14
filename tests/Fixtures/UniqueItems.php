<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

class UniqueItems extends Items
{

    /** @var array<string|array<string>> */
    protected array $unique_fields = [
        'id',
        [
            'parent',
            'name'
        ]
    ];

}
