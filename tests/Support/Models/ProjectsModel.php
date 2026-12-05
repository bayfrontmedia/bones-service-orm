<?php

namespace Bayfront\BonesService\Orm\Tests\Support\Models;

/**
 * Model scoped to tenant 7.
 */
class ProjectsModel extends TestModel
{

    protected string $table_name = 'projects';

    protected array $allowed_fields_write = [
        'id' => 'isInteger',
        'name' => 'isString',
        'tenant_id' => 'isInteger'
    ];

    protected array $unique_fields = [
        'name'
    ];

    protected array $allowed_fields_read = [
        'id',
        'name',
        'tenant_id'
    ];

    public function getScope(): array
    {
        return [
            'tenant_id' => 7
        ];
    }

}
