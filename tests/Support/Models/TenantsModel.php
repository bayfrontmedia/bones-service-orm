<?php

namespace Bayfront\BonesService\Orm\Tests\Support\Models;

use Bayfront\BonesService\Orm\Traits\SoftDeletes;

class TenantsModel extends TestModel
{

    use SoftDeletes;

    protected string $table_name = 'tenants';

    protected array $related_fields = [
        'owner' => UsersModel::class
    ];

    protected array $allowed_fields_read = [
        'id',
        'name',
        'owner'
    ];

    protected function getDeletedAtField(): string
    {
        return 'deleted_at';
    }

}
