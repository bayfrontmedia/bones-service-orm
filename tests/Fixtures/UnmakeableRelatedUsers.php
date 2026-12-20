<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

class UnmakeableRelatedUsers extends Users
{

    /** @var array<string, string> */
    protected array $related_fields = [
        'tenant' => UnmakeableTenants::class
    ];

}
