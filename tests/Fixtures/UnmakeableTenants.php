<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

use Bayfront\BonesService\Orm\OrmService;

/**
 * Cannot be made by the container, since $required cannot be resolved.
 */
class UnmakeableTenants extends Tenants
{

    public string $required;

    public function __construct(OrmService $ormService, string $required)
    {
        $this->required = $required;
        parent::__construct($ormService);
    }

}
