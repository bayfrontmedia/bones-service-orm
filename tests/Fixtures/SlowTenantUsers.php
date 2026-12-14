<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

class SlowTenantUsers extends Users
{

    /** @var array<string, string> */
    protected array $related_fields = [
        'tenant' => SlowTenants::class
    ];

}
