<?php

namespace Bayfront\BonesService\Orm\Tests\Support\Models;

class AuthorsModel extends TestModel
{

    protected string $table_name = 'authors';

    protected array $binary_fields = [
        'id'
    ];

    protected array $allowed_fields_read = [
        'id',
        'name'
    ];

}
