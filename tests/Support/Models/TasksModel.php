<?php

namespace Bayfront\BonesService\Orm\Tests\Support\Models;

class TasksModel extends TestModel
{

    protected string $table_name = 'tasks';

    protected array $related_fields = [
        'project' => ProjectsModel::class
    ];

    protected array $allowed_fields_read = [
        'id',
        'title',
        'project'
    ];

}
