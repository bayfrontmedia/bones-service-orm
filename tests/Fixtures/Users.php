<?php

namespace Bayfront\BonesService\Orm\Tests\Fixtures;

use Bayfront\BonesService\Orm\Exceptions\InvalidFieldException;
use Bayfront\BonesService\Orm\Models\ResourceModel;
use Bayfront\BonesService\Orm\OrmResource;
use Bayfront\BonesService\Orm\Traits\Castable;
use Bayfront\BonesService\Orm\Traits\HasNullableJsonField;
use Bayfront\BonesService\Orm\Traits\HasOmittedFields;
use Bayfront\BonesService\Orm\Traits\SoftDeletes;

class Users extends ResourceModel
{

    use Castable, HasNullableJsonField, HasOmittedFields, SoftDeletes;

    protected string $table_name = 'users';

    /** @var array<string, string> */
    protected array $related_fields = [
        'tenant' => Tenants::class
    ];

    /** @var array<string> */
    protected array $required_fields = [
        'name',
        'email'
    ];

    /** @var array<string, mixed> */
    protected array $allowed_fields_write = [
        'name' => 'isString',
        'email' => 'isString',
        'meta' => 'isArray',
        'tenant' => 'isInteger'
    ];

    /** @var array<string|array<string>> */
    protected array $unique_fields = [
        'email'
    ];

    /** @var array<string> */
    protected array $allowed_fields_read = [
        'id',
        'name',
        'email',
        'meta',
        'tenant'
    ];

    /** @var array<string> */
    protected array $search_fields = [
        'name'
    ];

    /**
     * Number of times onComplete was called.
     *
     * @var int
     */
    public int $completed = 0;

    protected function getDeletedAtField(): string
    {
        return 'deleted_at';
    }

    /**
     * @return array<string>
     */
    public function getOmittedFields(): array
    {
        return [
            'email'
        ];
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     * @throws InvalidFieldException
     */
    protected function onCreating(array $fields): array
    {

        if (isset($fields['meta']) && is_array($fields['meta'])) {
            $meta = $this->defineNullableJsonField($fields['meta']);
            $fields['meta'] = $meta === null ? null : $this->jsonEncode($meta);
        }

        return $fields;

    }

    /**
     * @param OrmResource $existing
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     * @throws InvalidFieldException
     */
    protected function onUpdating(OrmResource $existing, array $fields): array
    {

        if (isset($fields['meta']) && is_array($fields['meta'])) {
            $meta = $this->updateNullableJsonField($this->ormService, $this->table_name, $this->primary_key, $existing->getPrimaryKey(), 'meta', $fields['meta']);
            $fields['meta'] = $meta === null ? null : $this->jsonEncode($meta);
        }

        return $fields;

    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    protected function onRead(array $fields): array
    {

        if (isset($fields['meta']) && is_string($fields['meta'])) {
            $fields['meta'] = $this->jsonDecode($fields['meta']);
        }

        return $fields;

    }

    protected function onComplete(string $function): void
    {
        $this->completed++;
    }

    /**
     * Expose protected Castable methods for testing.
     *
     * @param string $method
     * @param mixed $value
     * @return mixed
     */
    public function cast(string $method, mixed $value): mixed
    {
        return match ($method) {
            'jsonEncode' => $this->jsonEncode($value),
            'jsonDecode' => $this->jsonDecode($value),
            'boolean' => $this->boolean($value),
            'integer' => $this->integer($value),
            'nullify' => $this->nullify($value),
            'slug' => $this->slug($value),
            'censor' => $this->censor($value),
            'timestamp' => $this->timestamp($value),
            default => $value
        };
    }

    /**
     * Expose protected HasNullableJsonField methods for testing.
     *
     * @param array<string, mixed> $array
     * @return array<string, mixed>|null
     * @throws InvalidFieldException
     */
    public function defineMeta(array $array): ?array
    {
        return $this->defineNullableJsonField($array);
    }

    /**
     * Expose protected HasNullableJsonField methods for testing.
     *
     * @param int $id
     * @param array<string, mixed> $array
     * @return array<string, mixed>|null
     * @throws InvalidFieldException
     */
    public function updateMeta(int $id, array $array): ?array
    {
        return $this->updateNullableJsonField($this->ormService, $this->table_name, $this->primary_key, $id, 'meta', $array);
    }

}
