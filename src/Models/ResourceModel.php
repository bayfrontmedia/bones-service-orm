<?php

namespace Bayfront\BonesService\Orm\Models;

use Bayfront\ArrayHelpers\Arr;
use Bayfront\Bones\Application\Utilities\App;
use Bayfront\BonesService\Orm\Exceptions\AlreadyExistsException;
use Bayfront\BonesService\Orm\Exceptions\DoesNotExistException;
use Bayfront\BonesService\Orm\Exceptions\InvalidFieldException;
use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\Exceptions\UnexpectedException;
use Bayfront\BonesService\Orm\Interfaces\QueryParserInterface;
use Bayfront\BonesService\Orm\OrmCollection;
use Bayfront\BonesService\Orm\OrmResource;
use Bayfront\BonesService\Orm\OrmService;
use Bayfront\BonesService\Orm\Utilities\ListQuery;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Query;
use Bayfront\StringHelpers\Str;
use Bayfront\Validator\Validator;
use Exception;
use PDOException;

abstract class ResourceModel extends OrmModel
{

    /**
     * @param OrmService $ormService
     */
    public function __construct(OrmService $ormService)
    {

        if (!isset($this->default_limit)) {
            $this->default_limit = (int)$ormService->getConfig('resource.default_limit', 100);
        }

        if (!isset($this->max_limit)) {
            $this->max_limit = (int)$ormService->getConfig('resource.max_limit', -1);
        }

        if (!isset($this->max_related_depth)) {
            $this->max_related_depth = (int)$ormService->getConfig('resource.max_related_depth', 3);
        }

        if (!isset($this->max_aggregates)) {
            $this->max_aggregates = (int)$ormService->getConfig('resource.max_aggregates', 10);
        }

        // Required readable fields

        $this->allowed_fields_read = array_unique(array_merge($this->allowed_fields_read, array_merge([
            $this->primary_key,
            $this->cursor_field
        ], $this->search_fields)));

        parent::__construct($ormService);

    }

    /**
     * Primary key field.
     * This field must be readable.
     *
     * @var string
     */
    protected string $primary_key = 'id';

    /**
     * Unique, sequential field to use for cursor-based pagination.
     * This field must be readable.
     *
     * @var string
     */
    protected string $cursor_field = 'id';

    /**
     * Related field definitions as:
     * column => ResourceModel::class
     *
     * This associates the column in this model's table with the primary key of the related ResourceModel.
     *
     * @var array
     */
    protected array $related_fields = [];

    /**
     * Fields which are required when creating resource.
     *
     * @var array
     */
    protected array $required_fields = [];

    /**
     * Rules for any fields which can be written to the resource.
     * If a field is required, use $required_fields instead.
     *
     * See: https://github.com/bayfrontmedia/php-validator/blob/master/docs/validator.md
     *
     * @var array
     */
    protected array $allowed_fields_write = [];

    /**
     * Fields which are stored as binary UUID.
     * These fields will be converted from UUID to binary when writing,
     * and from binary to UUID when reading.
     *
     * @var array
     */
    protected array $binary_fields = [];

    /**
     * Unique fields whose values are checked on create/update.
     * The database is queried once for each key.
     *
     * Uniqueness of a single field as a string, or across multiple fields as an array.
     *
     * *NOTE:** `null` values are always allowed.
     *
     * @var array
     */
    protected array $unique_fields = [];

    /**
     * Fields which can be read from the resource.
     *
     * @var array
     */
    protected array $allowed_fields_read = [
        'id'
    ];

    /**
     * Fields which are searched. These fields must be readable.
     * For best performance, all searchable fields should be indexed.
     *
     * When empty, the resource cannot be searched.
     *
     * @var array
     */
    protected array $search_fields = [];

    /**
     * Maximum related field depth allowed to query.
     *
     * @var int
     */
    protected int $max_related_depth;

    /**
     * Default query limit when none is specified.
     *
     * @var int
     */
    protected int $default_limit;

    /**
     * Maximum limit allowed to query, or -1 for unlimited.
     *
     * @var int
     */
    protected int $max_limit;

    /**
     * Maximum number of aggregate functions allowed to query.
     *
     * @var int
     */
    protected int $max_aggregates;

    /*
     * |--------------------------------------------------------------------------
     * | Validation
     * |--------------------------------------------------------------------------
     */

    /**
     * Check required fields exist before create.
     *
     * @param array $fields
     * @return void
     * @throws InvalidFieldException
     */
    private function checkRequiredFields(array $fields): void
    {

        foreach ($this->required_fields as $field) {
            if (!isset($fields[$field])) {
                throw new InvalidFieldException('Unable to create resource: Required field (' . $field . ') does not exist');
            }
        }

    }

    /**
     * Validate allowed fields before create/update.
     *
     * @param array $fields
     * @param string $action
     * @return void
     * @throws InvalidFieldException
     */
    private function validateAllowedFieldsWrite(array $fields, string $action): void
    {

        if (!empty(Arr::except($fields, array_keys($this->allowed_fields_write)))) {
            throw new InvalidFieldException('Unable to ' . $action . ' resource: Invalid field name(s)');
        }

        $validator = new Validator();

        $validator->validate($fields, $this->allowed_fields_write, false, true);

        if (!$validator->isValid()) {

            foreach ($validator->getMessages() as $field => $message) {
                $message = array_shift($message);
                throw new InvalidFieldException('Unable to ' . $action . ' resource: ' . $message . ' (' . $field . ')');
            }

        }

    }

    /**
     * Check related fields exist before create/update.
     *
     * NOTE:
     * Soft-deleted related fields are never included.
     *
     * @param array $fields
     * @param string $action
     * @return void
     * @throws DoesNotExistException
     * @throws UnexpectedException
     */
    private function checkRelatedFieldsExist(array $fields, string $action): void
    {

        foreach (array_keys($this->related_fields) as $column) {

            if (isset($fields[$column]) && !$this->getRelatedModel($column)->exists($fields[$column])) {
                throw new DoesNotExistException('Unable to ' . $action . ' resource: Related field (' . $column . ') does not exist');
            }

        }

    }

    /**
     * Check unique fields do not already exist before create/update.
     *
     * Uniqueness is only checked when at least one of the unique fields is being written,
     * and all of its fields have a non-null value.
     *
     * NOTE:
     * This check provides a helpful exception message, but the database's unique indexes
     * are what guarantee uniqueness.
     *
     * @param array $fields
     * @param string $action
     * @param OrmResource|null $existing (Existing resource when updating)
     * @return void
     * @throws AlreadyExistsException
     * @throws UnexpectedException
     */
    private function checkUniqueFields(array $fields, string $action, ?OrmResource $existing = null): void
    {

        foreach ($this->unique_fields as $unique) {

            $unique = (array)$unique;

            if (empty(Arr::only($fields, $unique))) {
                continue;
            }

            // Merge with existing values when updating

            $values = Arr::only(array_merge($existing?->read() ?? [], $fields), $unique);
            $values = array_filter($values, fn($value) => $value !== null);

            if (count($values) != count($unique)) { // null values are always allowed
                continue;
            }

            try {

                $query = $this->newQuery()->table($this->table_name);

                foreach ($this->uuidToBinaryFields($values) as $field => $value) {
                    $query->where($field, Query::OPERATOR_EQUALS, $value);
                }

                if ($existing !== null) { // Where not this resource
                    $query->where($this->primary_key, Query::OPERATOR_DOES_NOT_EQUAL, $this->primaryKeyToBinary($existing->getPrimaryKey()));
                }

                $count = $this->ormService->timeQuery(fn() => $query->aggregate(Query::AGGREGATE_COUNT));

            } catch (QueryException) {
                throw new UnexpectedException('Unable to ' . $action . ' resource: Error checking unique fields');
            }

            if ($count > 0) {

                if (count($unique) == 1) {
                    throw new AlreadyExistsException('Unable to ' . $action . ' resource: Unique field (' . $unique[0] . ') already exists');
                }

                throw new AlreadyExistsException('Unable to ' . $action . ' resource: Unique fields (' . implode(', ', $unique) . ') already exists');

            }

        }

    }

    /**
     * Check an upsert cannot overwrite an existing resource which is not readable,
     * such as one outside the model's scope or onReading conditions, or one which is soft-deleted.
     *
     * The primary key and unique fields are checked, so all unique keys of the table
     * must be defined as unique fields.
     *
     * @param array $fields
     * @return void
     * @throws DoesNotExistException
     * @throws UnexpectedException
     */
    private function checkUpsertExisting(array $fields): void
    {

        $unique_keys = array_merge([
            [$this->primary_key]
        ], $this->unique_fields);

        foreach ($unique_keys as $unique) {

            $unique = (array)$unique;

            $values = array_filter(Arr::only($fields, $unique), fn($value) => $value !== null);

            if (count($values) != count($unique)) { // Cannot match an existing resource
                continue;
            }

            // Find existing resource regardless of scope

            try {

                $query = $this->newQuery()->table($this->table_name)->select($this->primary_key);

                foreach ($this->uuidToBinaryFields($values) as $field => $value) {
                    $query->where($field, Query::OPERATOR_EQUALS, $value);
                }

                $existing = $this->ormService->timeQuery(fn() => $query->row());

            } catch (QueryException) {
                throw new UnexpectedException('Unable to upsert resource: Error checking existing resource');
            }

            if (is_array($existing) && !$this->exists($this->binaryToUuidFields($existing)[$this->primary_key])) {
                throw new DoesNotExistException('Unable to upsert resource: Existing resource does not exist');
            }

        }

    }

    /**
     * Is exception caused by a duplicate unique key?
     *
     * @param PDOException $e
     * @return bool
     */
    private function isDuplicateKeyException(PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062; // MySQL ER_DUP_ENTRY
    }

    /*
     * |--------------------------------------------------------------------------
     * | Related models
     * |--------------------------------------------------------------------------
     */

    /**
     * Related model instances.
     * Key = namespaced class, value = instance
     *
     * @var array
     */
    private array $related_models = [];

    /**
     * Get related model instance for a related field.
     *
     * @param string $column (Related field)
     * @return ResourceModel
     * @throws UnexpectedException
     */
    public function getRelatedModel(string $column): ResourceModel
    {

        if (!isset($this->related_fields[$column])) {
            throw new UnexpectedException('Unable to get related model: Invalid related field (' . $column . ')');
        }

        $namespaced_class = $this->related_fields[$column];

        if (isset($this->related_models[$namespaced_class])) {
            return $this->related_models[$namespaced_class];
        }

        if (!is_subclass_of($namespaced_class, ResourceModel::class)) {
            throw new UnexpectedException('Unable to get related model: Class (' . $namespaced_class . ') does not extend ' . ResourceModel::class);
        }

        try {
            $this->related_models[$namespaced_class] = $this->createRelatedModel($namespaced_class);
        } catch (Exception) {
            throw new UnexpectedException('Unable to get related model: Unable to create class (' . $namespaced_class . ')');
        }

        return $this->related_models[$namespaced_class];

    }

    /**
     * Create related model instance.
     *
     * @param string $namespaced_class
     * @return ResourceModel
     * @throws Exception
     */
    protected function createRelatedModel(string $namespaced_class): ResourceModel
    {
        return App::make($namespaced_class);
    }

    /*
     * |--------------------------------------------------------------------------
     * | Action lifecycle
     * |--------------------------------------------------------------------------
     */

    /**
     * Function which has begun.
     *
     * @var string
     */
    private string $has_begun = '';

    /**
     * Run an actionable method.
     *
     * The onBegin and onComplete methods are only called for the outermost action
     * (actions executed inside another are ignored), and onComplete is only called
     * if the action completes without throwing an exception.
     *
     * The read scope (e.g. withTrashed) is always reset once the outermost action ends,
     * even if an exception is thrown.
     *
     * Protected visibility for use in traits.
     *
     * @param string $function (Name of function)
     * @param callable $action
     * @return mixed (Value returned by the action)
     */
    protected function runAction(string $function, callable $action): mixed
    {

        $is_outermost = $this->has_begun === '';

        if ($is_outermost) {
            $this->has_begun = $function;
        }

        try {

            if ($is_outermost) {
                $this->onBegin($function);
            }

            $result = $action();

        } finally {

            if ($is_outermost) {
                $this->resetReadScope();
                $this->has_begun = '';
            }

        }

        if ($is_outermost) {
            $this->onComplete($function);
        }

        return $result;

    }

    /*
     * |--------------------------------------------------------------------------
     * | Scope
     * |--------------------------------------------------------------------------
     */

    /**
     * Get conditions which scope the resources of this model, such as to a tenant, as column => value.
     *
     * A null value checks for NULL, an array value checks for any of its values, and any other value checks for equality.
     *
     * The scope is applied to every query which reads this model's resources,
     * including when this model is joined as a related model by the list() method.
     * Unlike onReading, the scope therefore protects related resources.
     *
     * @return array
     */
    public function getScope(): array
    {
        return [];
    }

    /**
     * Get scope conditions, with UUIDs converted to binary for binary fields.
     *
     * @return array
     */
    private function getScopeConditions(): array
    {

        $conditions = $this->getScope();

        foreach ($conditions as $column => $value) {

            if (!in_array($column, $this->binary_fields)) {
                continue;
            }

            if (is_array($value)) {
                $conditions[$column] = array_map(fn($v) => is_string($v) ? Str::uuidToBin($v) : $v, $value);
            } else if (is_string($value)) {
                $conditions[$column] = Str::uuidToBin($value);
            }

        }

        return $conditions;

    }

    /**
     * Apply the scope and read scope to a query of this model's table.
     *
     * @param Query $query
     * @return void
     * @throws QueryException
     */
    private function applyScope(Query $query): void
    {

        foreach ($this->getScopeConditions() as $column => $value) {

            if (is_array($value)) {
                $query->where($column, Query::OPERATOR_IN, $value);
            } else {
                $query->where($column, Query::OPERATOR_EQUALS, $value); // A null value checks for NULL
            }

        }

        $this->applyReadScope($query);

    }

    /**
     * Get conditions used when this model is joined as a related model.
     *
     * This includes the scope, and excludes soft-deleted resources.
     *
     * @param string $alias (Alias of the joined table)
     * @return array (Conditions as column => value)
     */
    public function getJoinConditions(string $alias): array
    {

        $conditions = [];

        foreach ($this->getScopeConditions() as $column => $value) {
            $conditions[$alias . '.' . $column] = $value;
        }

        if ($this->getSoftDeleteField() !== null) {
            $conditions[$alias . '.' . $this->getSoftDeleteField()] = null;
        }

        return $conditions;

    }

    /*
     * |--------------------------------------------------------------------------
     * | Read scope and delete (overridden by the SoftDeletes trait)
     * |--------------------------------------------------------------------------
     */

    /**
     * Get the field used to save the soft-deleted date,
     * or null if the model is not soft-deletable.
     *
     * @return string|null
     */
    public function getSoftDeleteField(): ?string
    {
        return null;
    }

    /**
     * Apply the read scope to a query of this model's table
     * (e.g. exclude soft-deleted resources).
     *
     * @param Query $query
     * @return void
     * @throws QueryException
     * @noinspection PhpUnusedParameterInspection
     */
    protected function applyReadScope(Query $query): void
    {

    }

    /**
     * Reset the read scope to its default values.
     * Called once each action ends.
     *
     * @return void
     */
    protected function resetReadScope(): void
    {

    }

    /**
     * Delete resource from the database, and execute the deleted actions and events.
     *
     * @param OrmResource $resource
     * @return bool
     * @throws UnexpectedException
     */
    protected function performDelete(OrmResource $resource): bool
    {

        try {

            $deleted = $this->ormService->db->delete($this->table_name, [
                $this->primary_key => $this->primaryKeyToBinary($resource->getPrimaryKey())
            ]);

        } catch (QueryException) {
            throw new UnexpectedException('Unable to delete resource: Error building query');
        }

        if ($deleted) { // Ensure deleted from db
            $this->onDeleted($resource);
            $this->ormService->events->doEvent('orm.resource.deleted', $resource);
        }

        return $deleted;

    }

    /*
     * |--------------------------------------------------------------------------
     * | Binary UUID field helpers
     * |--------------------------------------------------------------------------
     */

    /**
     * Convert UUID strings to binary for binary fields in the given array.
     *
     * @param array $fields
     * @return array
     */
    protected function uuidToBinaryFields(array $fields): array
    {

        foreach ($this->binary_fields as $field) {

            if (isset($fields[$field]) && is_string($fields[$field])) {
                $fields[$field] = Str::uuidToBin($fields[$field]);
            }

        }

        return $fields;

    }

    /**
     * Convert binary strings to UUID for binary fields in the given array.
     *
     * @param array $fields
     * @return array
     */
    protected function binaryToUuidFields(array $fields): array
    {

        foreach ($this->binary_fields as $field) {

            if (isset($fields[$field]) && is_string($fields[$field])) {
                $fields[$field] = Str::binToUuid($fields[$field]);
            }

        }

        return $fields;

    }

    /**
     * Convert a primary key value to binary if the primary key is a binary field.
     *
     * @param mixed $primary_key_id
     * @return mixed
     */
    protected function primaryKeyToBinary(mixed $primary_key_id): mixed
    {

        if (in_array($this->primary_key, $this->binary_fields) && is_string($primary_key_id)) {
            return Str::uuidToBin($primary_key_id);
        }

        return $primary_key_id;

    }

    /*
     * |--------------------------------------------------------------------------
     * | List helpers
     * |--------------------------------------------------------------------------
     */

    /**
     * Ensure cursor field is removed if not requested.
     *
     * @param QueryParserInterface $parser
     * @param array $resource
     * @return array
     */
    private function removeCursorField(QueryParserInterface $parser, array $resource): array
    {

        $fields = $parser->getFields();

        /*
         * If $fields is empty (no fields were requested),
         * all readable fields are returned.
         * Do not remove the cursor field.
         */

        if (empty($fields)) {
            return $resource;
        }

        foreach ($fields as $field) {
            if ($field == $this->cursor_field || str_starts_with($field, '*')) {
                return $resource;
            }
        }

        return Arr::except($resource, $this->cursor_field);

    }

    /**
     * Format a listed resource, and any of its related resources:
     *
     * - Convert binary UUID fields to UUID strings
     * - Filter fields through each model's onRead method
     *
     * @param ResourceModel $model
     * @param array $resource
     * @return array
     * @throws UnexpectedException
     */
    private function formatListedResource(ResourceModel $model, array $resource): array
    {

        $resource = $model->binaryToUuidFields($resource);

        foreach (array_keys($model->related_fields) as $column) {

            if (isset($resource[$column]) && is_array($resource[$column])) {
                $resource[$column] = $this->formatListedResource($model->getRelatedModel($column), $resource[$column]);
            }

        }

        return $model->onRead($resource);

    }

    /**
     * Get base64-encoded cursor value of a listed resource, exactly as stored in the database.
     *
     * @param array $resource
     * @return string|null
     */
    private function encodeCursor(array $resource): ?string
    {

        if (!isset($resource[$this->cursor_field])) {
            return null;
        }

        return base64_encode((string)$resource[$this->cursor_field]);

    }

    /*
     * |--------------------------------------------------------------------------
     * | Actions
     * |--------------------------------------------------------------------------
     */

    /**
     * Filter fields before creating resource.
     *
     * @param array $fields
     * @return array
     */
    protected function onCreating(array $fields): array
    {
        return $fields;
    }

    /**
     * Actions to perform after a resource is created.
     *
     * @param OrmResource $resource
     * @return void
     */
    protected function onCreated(OrmResource $resource): void
    {

    }

    /**
     * Filter query before reading resource(s).
     *
     * @param Query $query
     * @return Query
     */
    protected function onReading(Query $query): Query
    {
        return $query;
    }

    /**
     * Filter fields after a resource is read.
     *
     * @param array $fields
     * @return array
     */
    protected function onRead(array $fields): array
    {
        return $fields;
    }

    /**
     * Filter fields before updating resource.
     *
     * @param OrmResource $existing
     * @param array $fields (Fields to update)
     * @return array
     * @noinspection PhpUnusedParameterInspection
     */
    protected function onUpdating(OrmResource $existing, array $fields): array
    {
        return $fields;
    }

    /**
     * Actions to perform after a resource is updated.
     *
     * @param OrmResource $resource (Newly updated resource)
     * @param OrmResource $previous (Previously existing resource)
     * @param array $fields (Updated fields)
     * @return void
     */
    protected function onUpdated(OrmResource $resource, OrmResource $previous, array $fields): void
    {

    }

    /**
     * Filter fields before writing to resource (creating and updating).
     *
     * @param array $fields
     * @return array
     */
    protected function onWriting(array $fields): array
    {
        return $fields;
    }

    /**
     * Actions to perform after a resource is written (created and updated).
     *
     * @param OrmResource $resource
     * @return void
     */
    protected function onWritten(OrmResource $resource): void
    {

    }

    /**
     * Actions to perform before a resource is deleted.
     *
     * @param OrmResource $resource
     * @return void
     */
    protected function onDeleting(OrmResource $resource): void
    {

    }

    /**
     * Actions to perform after a resource is deleted.
     *
     * @param OrmResource $resource
     * @return void
     */
    protected function onDeleted(OrmResource $resource): void
    {

    }

    /**
     * Called before any actionable ResourceModel function is executed.
     * Functions executed inside another are ignored.
     * The name of the function is passed as a parameter.
     *
     * @param string $function (Function which began)
     * @return void
     */
    protected function onBegin(string $function): void
    {

    }

    /**
     * Called after any actionable ResourceModel function is successfully executed.
     * Functions executed inside another are ignored.
     * The name of the function is passed as a parameter.
     *
     * This method is not called if the function throws an exception.
     *
     * @param string $function (Function which completed)
     * @return void
     */
    protected function onComplete(string $function): void
    {

    }

    /*
     * |--------------------------------------------------------------------------
     * | Getters
     * |--------------------------------------------------------------------------
     */

    /**
     * Get primary key field name.
     *
     * @return string
     */
    public function getPrimaryKey(): string
    {
        return $this->primary_key;
    }

    /**
     * Get cursor field name.
     *
     * @return string
     */
    public function getCursorField(): string
    {
        return $this->cursor_field;
    }

    /**
     * Get related field definitions as column => ResourceModel::class.
     *
     * @return array
     */
    public function getRelatedFields(): array
    {
        return $this->related_fields;
    }

    /**
     * Get fields which are required when creating resource.
     *
     * @return array
     */
    public function getRequiredFields(): array
    {
        return $this->required_fields;
    }

    /**
     * Get rules for any fields which can be written to the resource.
     *
     * @return array
     */
    public function getAllowedFieldsWrite(): array
    {
        return $this->allowed_fields_write;
    }

    /**
     * Get fields which are stored as binary UUID.
     *
     * @return array
     */
    public function getBinaryFields(): array
    {
        return $this->binary_fields;
    }

    /**
     * Get fields which can be read from the resource.
     *
     * @return array
     */
    public function getAllowedFieldsRead(): array
    {
        return $this->allowed_fields_read;
    }

    /**
     * Get fields which are searched.
     *
     * @return array
     */
    public function getSearchFields(): array
    {
        return $this->search_fields;
    }

    /**
     * Get maximum related field depth allowed to query.
     *
     * @return int
     */
    public function getMaxRelatedDepth(): int
    {
        return $this->max_related_depth;
    }

    /**
     * Get default query limit.
     *
     * @return int
     */
    public function getDefaultLimit(): int
    {
        return $this->default_limit;
    }

    /**
     * Get maximum limit allowed to query, or -1 for unlimited.
     *
     * @return int
     */
    public function getMaxLimit(): int
    {
        return $this->max_limit;
    }

    /**
     * Get maximum number of aggregate functions allowed to query.
     *
     * @return int
     */
    public function getMaxAggregates(): int
    {
        return $this->max_aggregates;
    }

    /*
     * |--------------------------------------------------------------------------
     * | Public methods
     * |--------------------------------------------------------------------------
     */

    /**
     * Get total number of resources.
     *
     * Query is filtered through the onReading method.
     *
     * @return int
     * @throws UnexpectedException
     */
    public function getCount(): int
    {

        return $this->runAction(__FUNCTION__, function (): int {

            try {

                $query = $this->newQuery()->table($this->table_name);
                $this->applyScope($query);
                $query = $this->onReading($query);

                $count = $this->ormService->timeQuery(fn() => $query->aggregate(Query::AGGREGATE_COUNT));

            } catch (QueryException) {
                throw new UnexpectedException('Unable to get count: Error building query');
            }

            return (int)$count;

        });

    }

    /**
     * Does resource exist?
     *
     * Query is filtered through the onReading method.
     *
     * @param mixed $primary_key_id
     * @return bool
     * @throws UnexpectedException
     */
    public function exists(mixed $primary_key_id): bool
    {

        return $this->runAction(__FUNCTION__, function () use ($primary_key_id): bool {

            try {

                $query = $this->newQuery()->table($this->table_name)
                    ->where($this->primary_key, Query::OPERATOR_EQUALS, $this->primaryKeyToBinary($primary_key_id));

                $this->applyScope($query);
                $query = $this->onReading($query);

                $count = $this->ormService->timeQuery(fn() => $query->aggregate(Query::AGGREGATE_COUNT));

            } catch (QueryException) {
                throw new UnexpectedException('Unable to query exists: Error building query');
            }

            return $count > 0;

        });

    }

    /**
     * Create new resource.
     *
     * @param array $fields
     * @return OrmResource
     * @throws AlreadyExistsException
     * @throws DoesNotExistException
     * @throws InvalidFieldException
     * @throws UnexpectedException
     */
    public function create(array $fields): OrmResource
    {
        return $this->runAction(__FUNCTION__, fn(): OrmResource => $this->createResource($fields, false));
    }

    /**
     * Create new resource, or overwrite an existing resource when upserting.
     *
     * @param array $fields
     * @param bool $is_upsert
     * @return OrmResource
     * @throws AlreadyExistsException
     * @throws DoesNotExistException
     * @throws InvalidFieldException
     * @throws UnexpectedException
     */
    private function createResource(array $fields, bool $is_upsert): OrmResource
    {

        $this->checkRequiredFields($fields);
        $this->validateAllowedFieldsWrite($fields, 'create');
        $this->checkRelatedFieldsExist($fields, 'create');

        if ($is_upsert === false) {
            $this->checkUniqueFields($fields, 'create');
        }

        $fields = $this->onWriting($this->onCreating($fields));

        if ($is_upsert === true) {
            $this->checkUpsertExisting($fields);
        }

        // Create, overwriting existing values when upserting

        try {

            $created = $this->ormService->db->insert($this->table_name, $this->uuidToBinaryFields($fields), $is_upsert);

        } catch (PDOException $e) {

            if ($this->isDuplicateKeyException($e)) {
                throw new AlreadyExistsException('Unable to create resource: Unique field already exists');
            }

            throw $e;

        } catch (QueryException) {
            throw new UnexpectedException('Unable to create resource: Error building query');
        }

        if (!$created) {
            throw new UnexpectedException('Unable to create resource');
        }

        // Use original (non-binary) primary key for find()

        $resource = $this->find($fields[$this->primary_key] ?? $this->ormService->db->lastInsertId());

        $this->onCreated($resource);
        $this->onWritten($resource);

        $this->ormService->events->doEvent('orm.resource.created', $resource);

        return $resource;

    }

    /**
     * List resources.
     *
     * @param QueryParserInterface $parser
     * @param bool $list_all (Override any limits to list all existing)
     * @return OrmCollection
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    public function list(QueryParserInterface $parser, bool $list_all = false): OrmCollection
    {

        return $this->runAction(__FUNCTION__, function () use ($parser, $list_all): OrmCollection {

            try {
                $query = $this->newQuery()->table($this->table_name);
                $this->applyScope($query);
            } catch (QueryException) {
                throw new UnexpectedException('Unable to list resource: Error building query');
            }

            $list_query = new ListQuery($this, $query, $parser);

            $query = $this->onReading($list_query->build($list_all));

            $results = $this->ormService->timeQuery(fn() => $query->get());

            if ($list_query->isReversed()) {
                $results = array_reverse($results);
            }

            // Cursors must be encoded before results are formatted

            $first_cursor = $this->encodeCursor($results[0] ?? []);
            $last_cursor = $this->encodeCursor($results[array_key_last($results)] ?? []);

            foreach ($results as $k => $result) {
                $result = $this->removeCursorField($parser, $list_query->formatResult($result));
                $results[$k] = $this->formatListedResource($this, $result);
            }

            return new OrmCollection($this, $query, $parser, $results, $list_query->getLimit(), $first_cursor, $last_cursor);

        });

    }

    /**
     * Get entire resource.
     *
     * @param mixed $primary_key_id
     * @param array $fields (Fields to read, or empty for all readable)
     * @return array
     * @throws DoesNotExistException
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    public function read(mixed $primary_key_id, array $fields = []): array
    {

        return $this->runAction(__FUNCTION__, function () use ($primary_key_id, $fields): array {

            if (empty($fields)) {
                $fields = $this->allowed_fields_read;
            }

            foreach ($fields as $field) {
                if (!in_array($field, $this->allowed_fields_read)) {
                    throw new InvalidRequestException('Unable to read resource: Invalid field (' . $field . ')');
                }
            }

            try {

                $query = $this->newQuery()->table($this->table_name)
                    ->select($fields)
                    ->where($this->primary_key, Query::OPERATOR_EQUALS, $this->primaryKeyToBinary($primary_key_id));

                $this->applyScope($query);
                $query = $this->onReading($query);

            } catch (QueryException) {
                throw new UnexpectedException('Unable to read resource: Error building query');
            }

            $resource = $this->ormService->timeQuery(fn() => $query->row());

            if (!$resource) {
                throw new DoesNotExistException('Resource does not exist');
            }

            return $this->onRead($this->binaryToUuidFields($resource));

        });

    }

    /**
     * Return OrmResource instance for a single resource.
     *
     * @param mixed $primary_key_id
     * @return OrmResource
     * @throws DoesNotExistException
     * @throws UnexpectedException
     */
    public function find(mixed $primary_key_id): OrmResource
    {
        return $this->runAction(__FUNCTION__, fn(): OrmResource => new OrmResource($this, $primary_key_id));
    }

    /**
     * Replicate existing resource.
     *
     * @param mixed $primary_key_id (Resource to replicate)
     * @param array $fields (Overwrite existing field values)
     * @return OrmResource
     * @throws AlreadyExistsException
     * @throws DoesNotExistException
     * @throws InvalidFieldException
     * @throws UnexpectedException
     */
    public function replicate(mixed $primary_key_id, array $fields = []): OrmResource
    {

        return $this->runAction(__FUNCTION__, function () use ($primary_key_id, $fields): OrmResource {

            // Only keep allowed fields to write

            try {
                $existing = Arr::only($this->read($primary_key_id), array_keys($this->allowed_fields_write));
            } catch (InvalidRequestException) {
                throw new UnexpectedException('Unable to replicate resource: Error reading existing resource');
            }

            // Merge with new field values

            return $this->createResource(array_merge($existing, $fields), false);

        });

    }

    /**
     * Update existing resource.
     *
     * @param mixed $primary_key_id
     * @param array $fields
     * @return OrmResource
     * @throws AlreadyExistsException
     * @throws DoesNotExistException
     * @throws InvalidFieldException
     * @throws UnexpectedException
     */
    public function update(mixed $primary_key_id, array $fields): OrmResource
    {

        return $this->runAction(__FUNCTION__, function () use ($primary_key_id, $fields): OrmResource {

            // Check exists

            $previous = $this->find($primary_key_id);

            $this->validateAllowedFieldsWrite($fields, 'update');
            $this->checkRelatedFieldsExist($fields, 'update');
            $this->checkUniqueFields($fields, 'update', $previous);

            $fields = $this->onWriting($this->onUpdating($previous, $fields));

            if (!empty($fields)) {

                try {

                    $this->ormService->db->update($this->table_name, $this->uuidToBinaryFields($fields), [
                        $this->primary_key => $this->primaryKeyToBinary($primary_key_id)
                    ]);

                } catch (PDOException $e) {

                    if ($this->isDuplicateKeyException($e)) {
                        throw new AlreadyExistsException('Unable to update resource: Unique field already exists');
                    }

                    throw $e;

                } catch (QueryException) {
                    throw new UnexpectedException('Unable to update resource: Error building query');
                }

            }

            $resource = $this->find($primary_key_id);

            $this->onUpdated($resource, $previous, $fields);
            $this->onWritten($resource);

            $this->ormService->events->doEvent('orm.resource.updated', $resource, $previous, $fields);

            return $resource;

        });

    }

    /**
     * Upsert resource.
     *
     * This will create a new resource, or update a resource if one with matching unique field values already exist.
     *
     * A DoesNotExistException will be thrown if the existing resource cannot be read, such as when it is outside
     * the model's scope or onReading conditions, or is soft-deleted and the methods withTrashed or onlyTrashed are not used.
     * All unique keys of the table must be defined as unique fields.
     *
     * @param array $fields
     * @return OrmResource
     * @throws DoesNotExistException
     * @throws InvalidFieldException
     * @throws UnexpectedException
     */
    public function upsert(array $fields): OrmResource
    {

        return $this->runAction(__FUNCTION__, function () use ($fields): OrmResource {

            try {
                return $this->createResource($fields, true);
            } catch (AlreadyExistsException) { // Existing values are overwritten, so this should never be thrown
                throw new UnexpectedException('Unexpected error upserting resource');
            }

        });

    }

    /**
     * Delete single resource.
     *
     * To permanently delete a soft-deleted resource, use the hardDelete() method instead.
     *
     * @param mixed $primary_key_id
     * @return bool
     * @throws UnexpectedException
     */
    public function delete(mixed $primary_key_id): bool
    {

        return $this->runAction(__FUNCTION__, function () use ($primary_key_id): bool {

            try {
                $resource = $this->find($primary_key_id);
            } catch (DoesNotExistException) {
                return false;
            }

            $this->onDeleting($resource);

            return $this->performDelete($resource);

        });

    }

}
