<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

use Bayfront\BonesService\Orm\Models\ResourceModel;
use Bayfront\BonesService\Orm\OrmResource;
use Bayfront\BonesService\Orm\Traits\Prunable;
use Bayfront\BonesService\Orm\Traits\SoftDeletes;

/**
 * Model with a binary UUID primary key.
 */
class Items extends ResourceModel
{

    use Prunable, SoftDeletes;

    protected string $table_name = 'items';

    /** @var array<string, string> */
    protected array $related_fields = [
        'parent' => Items::class
    ];

    /** @var array<string> */
    protected array $required_fields = [
        'name'
    ];

    /** @var array<string, mixed> */
    protected array $allowed_fields_write = [
        'id' => 'isString',
        'name' => 'isString',
        'parent' => 'isString',
        'created_at' => 'isString'
    ];

    /** @var array<string> */
    protected array $binary_fields = [
        'id',
        'parent'
    ];

    /** @var array<string> */
    protected array $allowed_fields_read = [
        'id',
        'name',
        'parent',
        'created_at'
    ];

    /**
     * Fields passed to the last onUpdated call.
     *
     * @var array<string, mixed>
     */
    public array $updated_fields = [];

    protected function getDeletedAtField(): string
    {
        return 'deleted_at';
    }

    protected function getPruneField(): string
    {
        return 'created_at';
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    protected function onCreating(array $fields): array
    {

        if (!isset($fields['id'])) {
            $fields['id'] = $this->createUuid();
        }

        return $fields;

    }

    /**
     * @param OrmResource $resource
     * @param OrmResource $previous
     * @param array<string, mixed> $fields
     * @return void
     */
    protected function onUpdated(OrmResource $resource, OrmResource $previous, array $fields): void
    {
        $this->updated_fields = $fields;
    }

}
