<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

use Bayfront\BonesService\Orm\Models\ResourceModel;

/**
 * The "secret" column is not readable.
 */
class Accounts extends ResourceModel
{

    protected string $table_name = 'accounts';

    protected string $cursor_field = 'name';

    /** @var array<string, mixed> */
    protected array $allowed_fields_write = [
        'name' => 'isString'
    ];

    /** @var array<string> */
    protected array $allowed_fields_read = [
        'id',
        'name'
    ];

    /** @var array<string> */
    protected array $search_fields = [
        'name'
    ];

}
