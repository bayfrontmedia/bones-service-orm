<?php

namespace Bayfront\BonesService\Orm\Tests\Support\Models;

class PostsModel extends TestModel
{

    protected string $table_name = 'posts';

    protected array $related_fields = [
        'author' => AuthorsModel::class
    ];

    protected array $binary_fields = [
        'id',
        'author'
    ];

    protected array $allowed_fields_read = [
        'id',
        'author',
        'title'
    ];

}
