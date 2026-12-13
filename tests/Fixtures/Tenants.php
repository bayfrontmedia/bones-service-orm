<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

use Bayfront\BonesService\Orm\Models\ResourceModel;

class Tenants extends ResourceModel
{

    protected string $table_name = 'tenants';

    /** @var array<string, string> */
    protected array $related_fields = [
        'owner' => Users::class
    ];

    /** @var array<string> */
    protected array $required_fields = [
        'name'
    ];

    /** @var array<string, mixed> */
    protected array $allowed_fields_write = [
        'name' => 'isString',
        'owner' => 'isInteger'
    ];

    /** @var array<string> */
    protected array $allowed_fields_read = [
        'id',
        'name',
        'owner'
    ];

}
