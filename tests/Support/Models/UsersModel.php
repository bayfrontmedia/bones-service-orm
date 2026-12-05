<?php

namespace Bayfront\BonesService\Orm\Tests\Support\Models;

class UsersModel extends TestModel
{

    protected string $table_name = 'users';

    protected array $related_fields = [
        'tenant' => TenantsModel::class
    ];

    protected array $allowed_fields_read = [
        'id',
        'name',
        'email',
        'meta',
        'tenant',
        'created_at'
    ];

    protected array $search_fields = [
        'name',
        'email'
    ];

}
