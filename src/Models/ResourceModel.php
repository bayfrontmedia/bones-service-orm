<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

namespace Bayfront\BonesService\Orm\Models;

use Bayfront\ArrayHelpers\Arr;
use Bayfront\Bones\Application\Utilities\App;
use Bayfront\Bones\Application\Utilities\Helpers;
use Bayfront\BonesService\Orm\Exceptions\AlreadyExistsException;
use Bayfront\BonesService\Orm\Exceptions\DoesNotExistException;
use Bayfront\BonesService\Orm\Exceptions\InvalidFieldException;
use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\Exceptions\UnexpectedException;
use Bayfront\BonesService\Orm\Interfaces\QueryParserInterface;
use Bayfront\BonesService\Orm\OrmCollection;
use Bayfront\BonesService\Orm\OrmResource;
use Bayfront\BonesService\Orm\OrmService;
use Bayfront\BonesService\Orm\Traits\SoftDeletes;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Query;
use Bayfront\StringHelpers\Str;
use Bayfront\Validator\Validator;
use Exception;
use PDOException;
use Stringable;

abstract class ResourceModel extends OrmModel
{

    /**
     * @param OrmService $ormService
     */
    public function __construct(OrmService $ormService)
    {

        if (!isset($this->default_limit)) {
            $this->default_limit = $this->getConfigInt($ormService, 'resource.default_limit', 100);
        }

        if (!isset($this->max_limit)) {
            $this->max_limit = $this->getConfigInt($ormService, 'resource.max_limit', -1);
        }

        if (!isset($this->max_related_depth)) {
            $this->max_related_depth = $this->getConfigInt($ormService, 'resource.max_related_depth', 3);
        }

        // Required readable fields

        $this->allowed_fields_read = array_unique(array_merge($this->allowed_fields_read, array_merge([
            $this->primary_key,
            $this->cursor_field
        ], $this->search_fields)));

        parent::__construct($ormService);

    }

    /**
     * Get ORM service configuration value as an integer.
     *
     * @param OrmService $ormService
     * @param string $key
     * @param int $default
     * @return int
     */
    private function getConfigInt(OrmService $ormService, string $key, int $default): int
    {

        $value = $ormService->getConfig($key, $default);

        if (is_scalar($value) || $value === null) {
            return (int)$value;
        }

        return $default;

    }

    /**
     * Primary key field.
     * This field is always readable, and is added to $allowed_fields_read if not defined.
     *
     * @var string
     */
    protected string $primary_key = 'id';

    /**
     * Unique, sequential field to use for cursor-based pagination.
     * This field is always readable, and is added to $allowed_fields_read if not defined.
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
     * @var array<string, string>
     */
    protected array $related_fields = [];

    /**
     * Fields which are required when creating resource.
     *
     * @var array<string>
     */
    protected array $required_fields = [];

    /**
     * Rules for any fields which can be written to the resource.
     * If a field is required, use $required_fields instead.
     *
     * See: https://github.com/bayfrontmedia/php-validator/blob/master/docs/validator.md
     *
     * @var array<string, mixed>
     */
    protected array $allowed_fields_write = [];

    /**
     * Fields which are stored as binary UUID.
     * These fields will be converted from UUID to binary when writing,
     * and from binary to UUID when reading.
     *
     * Binary fields are excluded from search queries as they cannot be searched using LIKE.
     *
     * @var array<string>
     */
    protected array $binary_fields = [];

    /**
     * Unique fields whose values are checked on create/update.
     * All keys are checked using a single query.
     *
     * Uniqueness of a single field as a string, or across multiple fields as an array.
     *
     * **NOTE:** `null` values are always allowed.
     *
     * @var array<string|array<string>>
     */
    protected array $unique_fields = [];

    /**
     * Fields which can be read from the resource.
     *
     * @var array<string>
     */
    protected array $allowed_fields_read = [
        'id'
    ];

    /**
     * Fields which are searched. These fields are always readable, and are added to $allowed_fields_read if not defined.
     * For best performance, all searchable fields should be indexed.
     *
     * When empty, all readable fields will be used.
     *
     * @var array<string>
     */
    protected array $search_fields = [];

    /**
     * Maximum related field depth allowed to query.
     * If set, this value overrides the ORM service config value.
     *
     * @var int
     */
    protected int $max_related_depth;

    /**
     * Default query limit when none is specified.
     * If set, this value overrides the ORM service config value.
     *
     * @var int
     */
    protected int $default_limit;

    /**
     * Maximum limit allowed to query, or -1 for unlimited.
     * If set, this value overrides the ORM service config value.
     *
     * @var int
     */
    protected int $max_limit;

    /**
     * Validate allowed fields before create/update.
     *
     * @param array<string, mixed> $fields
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
     * Check unique field values using a single query,
     * and throw exception for the first unique field (or fields) whose values already exist.
     *
     * @param array<int|string, array<string, mixed>> $checks (Field values to check, keyed by $unique_fields key)
     * @param mixed $primary_key_id (Primary key of resource to exclude, or null to exclude none)
     * @param string $action (create or update)
     * @return void
     * @throws AlreadyExistsException
     */
    private function throwIfUniqueExists(array $checks, mixed $primary_key_id, string $action): void
    {

        if (empty($checks)) {
            return;
        }

        $selects = [];
        $params = [];

        foreach (array_values($checks) as $i => $values) {

            $where = [];

            foreach ($values as $field => $value) {

                // Convert UUID to binary for binary fields when checking uniqueness

                if (in_array($field, $this->binary_fields) && is_string($value)) {
                    $value = $this->uuidToBinary($value);
                }

                $where[] = $field . ' = ?';
                $params[] = $value;

            }

            // Where not this ID

            if ($primary_key_id !== null) {
                $where[] = $this->primary_key . ' != ?';
                $params[] = $this->primaryKeyToBinary($primary_key_id);
            }

            $selects[] = 'EXISTS(SELECT 1 FROM ' . $this->table_name . ' WHERE ' . implode(' AND ', $where) . ') AS u' . $i;

        }

        $result = $this->ormService->db->row('SELECT ' . implode(', ', $selects), $params);

        foreach (array_keys($checks) as $i => $key) {

            if (is_array($result) && !empty($result['u' . $i])) {

                $field = $this->unique_fields[$key];

                if (is_array($field)) {
                    throw new AlreadyExistsException('Unable to ' . $action . ' resource: Unique fields (' . implode(', ', $field) . ') already exists');
                }

                throw new AlreadyExistsException('Unable to ' . $action . ' resource: Unique field (' . $field . ') already exists');

            }

        }

    }

    /**
     * Check related fields exist before create/update.
     *
     * NOTE:
     * Soft-deleted related fields are never included.
     *
     * @param array<string, mixed> $fields
     * @param string $action
     * @return void
     * @throws DoesNotExistException
     * @throws UnexpectedException
     */
    private function checkRelatedFieldsExist(array $fields, string $action): void
    {

        foreach ($this->related_fields as $column => $namespaced_class) {

            if (isset($fields[$column])) {

                $related_model = $this->getRelatedModel($namespaced_class);

                if (!$related_model->exists($fields[$column])) {
                    throw new DoesNotExistException('Unable to ' . $action . ' resource: Related field (' . $column . ') does not exist');
                }

            }

        }

    }

    /**
     * Decode and validate cursor value.
     *
     * @param string $cursor
     * @param string $pagination_method
     * @return string
     * @throws InvalidRequestException
     */
    private function decodeCursor(string $cursor, string $pagination_method): string
    {

        $cursor = base64_decode($cursor, true);

        if ($cursor === false) {
            throw new InvalidRequestException('Unable to list resource: Invalid ' . $pagination_method . ' cursor value');
        }

        return $cursor;

    }

    /**
     * Is the list paginated using a cursor?
     *
     * This includes the first page, which requests cursors without a before or after value.
     *
     * @param QueryParserInterface $parser
     * @return bool
     */
    private function isCursorPagination(QueryParserInterface $parser): bool
    {
        return in_array($parser->getPaginationMethod(), [$parser::PAGINATION_BEFORE, $parser::PAGINATION_AFTER], true)
            || strtolower($parser->getPagination()) === $parser::PAGINATION_CURSOR;
    }

    /**
     * Is the list sorted by the cursor field in descending order?
     *
     * A cursor only contains the value of the cursor field,
     * so it can only identify a position in a list which is sorted by that field.
     *
     * @param array<mixed> $sort
     * @return bool
     * @throws InvalidRequestException
     */
    private function isCursorSortDescending(array $sort): bool
    {

        if (empty($sort)) {
            return false;
        }

        $field = count($sort) === 1 ? reset($sort) : null;

        if ($field === '-' . $this->cursor_field) {
            return true;
        }

        if ($field === $this->cursor_field || $field === '+' . $this->cursor_field) {
            return false;
        }

        throw new InvalidRequestException('Unable to list resource: Cursor pagination must be sorted only by the cursor field (' . $this->cursor_field . ')');

    }

    /*
     * |--------------------------------------------------------------------------
     * | Start list-related methods
     * |--------------------------------------------------------------------------
     */

    /**
     * Related resource instances.
     * Key = namespaced class, value = instance
     *
     * @var array<string, ResourceModel>
     */
    private array $resource_instances = [];

    /**
     * Joins to add to list() query.
     * Prevents the same table from being joined more than once.
     *
     * @var array<string, array<string, string>>
     */
    private array $list_joins = [];

    /**
     * Get prefixed field name for SELECT AS from the selectListFields method.
     *
     * @param string $table_name
     * @param string $field
     * @param string $column
     * @return string
     */
    private function getPrefixedField(string $table_name, string $field, string $column): string
    {
        if ($column == '') {
            return $table_name . '.' . $field;
        } else { // Related field
            return $column . '.' . $field;
        }
    }

    /**
     * Get related model instance.
     *
     * @param string $namespaced_class
     * @return ResourceModel
     * @throws UnexpectedException
     */
    private function getRelatedModel(string $namespaced_class): ResourceModel
    {

        if (!is_subclass_of($namespaced_class, ResourceModel::class)) {
            throw new UnexpectedException('Unable to get related model: Class (' . $namespaced_class . ') does not extend ' . ResourceModel::class);
        }


        if (isset($this->resource_instances[$namespaced_class])) {

            return $this->resource_instances[$namespaced_class];

        } else {

            try {

                // Related models share the same OrmService instance

                /** @var ResourceModel $rel_model */
                $rel_model = App::make($namespaced_class, [
                    'ormService' => $this->ormService
                ]);

            } catch (Exception $e) {
                throw new UnexpectedException('Unable to get related model: Unable to create class (' . $namespaced_class . ')', 0, $e);
            }

            $this->resource_instances[$namespaced_class] = $rel_model;

            return $rel_model;

        }

    }

    /**
     * Ensure filter is only applied once per joined table reference.
     *
     * @var array<string>
     */
    private array $soft_deleted_models = [];

    /**
     * Filter soft-deleted related fields.
     *
     * @param Query $query
     * @param ResourceModel $model
     * @param string|null $table_ref
     * @return void
     * @throws InvalidRequestException
     */
    private function filterSoftDeletedRelatedFields(Query $query, ResourceModel $model, ?string $table_ref = null): void
    {

        /*
         * Trait: SoftDeletes
         */

        $model_soft_deletes = $this->getSoftDeletes($model);

        if ($model_soft_deletes === null) {
            return;
        }

        $table_ref = $table_ref ?? $model->table_name;

        // Apply at most once per joined alias/table reference
        if (in_array($table_ref, $this->soft_deleted_models)) {
            return;
        }

        $this->soft_deleted_models[] = $table_ref;

        $deleted_at_field = $model_soft_deletes['field'];

        $soft_deletes = $this->getSoftDeletes($this);

        if ($soft_deletes !== null) {

            if ($soft_deletes['only_trashed'] === true) {

                try {
                    $query->where($table_ref . '.' . $deleted_at_field, $query::OPERATOR_NOT_NULL, true);
                } catch (QueryException) {
                    throw new InvalidRequestException('Unable to list resource: Invalid filter for only trashed related soft delete field (' . $deleted_at_field . ')');
                }

            } else if ($soft_deletes['with_trashed'] === false) {

                try {
                    $query->where($table_ref . '.' . $deleted_at_field, $query::OPERATOR_NULL, true);
                } catch (QueryException) {
                    throw new InvalidRequestException('Unable to list resource: Invalid filter for related soft delete field (' . $deleted_at_field . ')');
                }

            }

        } else {

            try {
                $query->where($table_ref . '.' . $deleted_at_field, $query::OPERATOR_NULL, true);
            } catch (QueryException) {
                throw new InvalidRequestException('Unable to list resource: Invalid filter for related soft delete field (' . $deleted_at_field . ')');
            }

        }

    }

    /*
     * $joined_tables tracks already-joined related tables to prevent duplicate JOINs.
     * The key is a composite of the related table name and the parent join condition
     * (e.g., "app_contacts:app_attendance.contact"), so the same table joined via a
     * different parent column will still receive a unique alias.
     */
    /** @var array<string, string> */
    private array $joined_tables = []; // key = "related_table:parent_table.parent_column", value = alias

    private int $join_count = 0;

    /**
     * Related model instance of each joined alias.
     * Key = alias, value = ResourceModel instance
     *
     * @var array<string, ResourceModel>
     */
    private array $join_alias_models = [];

    /**
     * Get an existing alias for a related join, or create the join if needed.
     *
     * The join key includes the parent alias/table and the relationship field
     * so the same relationship path always resolves to the same alias.
     *
     * @param ResourceModel $parent_model
     * @param string $parent_alias
     * @param string $related_field
     * @return string
     * @throws UnexpectedException
     */
    private function getOrCreateJoinAlias(ResourceModel $parent_model, string $parent_alias, string $related_field): string
    {

        if (!isset($parent_model->related_fields[$related_field])) {
            throw new UnexpectedException('Unable to get related model: Invalid related field (' . $related_field . ')');
        }

        $rel_model = $this->getRelatedModel($parent_model->related_fields[$related_field]);

        // Canonical key for this exact relationship path
        $join_key = $rel_model->getTableName() . ':' . $parent_alias . '.' . $related_field;

        if (isset($this->joined_tables[$join_key])) {
            return $this->joined_tables[$join_key];
        }

        $rel_alias = $this->getTableAlias($rel_model->getTableName());

        $this->list_joins[$rel_model->getTableName() . ' AS ' . $rel_alias] = [
            $parent_alias . '.' . $related_field => $rel_alias . '.' . $rel_model->primary_key
        ];

        $this->joined_tables[$join_key] = $rel_alias;
        $this->join_alias_models[$rel_alias] = $rel_model;

        return $rel_alias;

    }

    /**
     * @param string $table_name
     * @return string
     */
    private function getTableAlias(string $table_name): string
    {
        $this->join_count++;

        preg_match_all('/(?:^|_)([a-zA-Z])/', $table_name, $matches);
        return implode('', $matches[1]) . $this->join_count;
    }

    /**
     * Create nested joins for filter fields > 1 level deep up to the max_related_depth.
     *
     * @param array<string> $field_parts Array of field path parts (e.g., ['tenant', 'owner', 'name'])
     * @param ResourceModel $model Current model to traverse from
     * @param string $parent_alias Alias of the parent table (or table name for first level)
     * @param string $type Type of field used in exception messages (e.g., filter or sort)
     * @return string|null The final field reference (alias.column) or null if invalid
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function createNestedFilterJoins(array $field_parts, ResourceModel $model, string $parent_alias, string $type = 'filter'): ?string
    {

        if (count($field_parts) < 2) {
            return null;
        } else if (count($field_parts) > $this->max_related_depth) {
            throw new InvalidRequestException('Unable to list resource: Request exceeds maximum related ' . $type . ' depth (' . $this->max_related_depth . ')');
        }

        $related_field = array_shift($field_parts);
        $column_name = $field_parts[count($field_parts) - 1];

        // Check if the related field exists in this model

        if (!isset($model->related_fields[$related_field])) {
            throw new InvalidRequestException('Unable to list resource: Invalid ' . $type . ' field (' . $related_field . ')');
        }

        // Verify the related field is readable

        if (!in_array($related_field, $model->allowed_fields_read)) {
            throw new InvalidRequestException('Unable to list resource: Invalid ' . $type . ' field (' . $related_field . ')');
        }

        $rel_model = $this->getRelatedModel($model->related_fields[$related_field]);

        // Create join for this level

        $rel_alias = $this->getOrCreateJoinAlias($model, $parent_alias, $related_field);

        // If at the final field level (column_name is the actual column)

        if (count($field_parts) === 1) {

            // Verify the column is readable

            if (!in_array($column_name, $rel_model->allowed_fields_read)) {
                throw new InvalidRequestException('Unable to list resource: Invalid ' . $type . ' field (' . $column_name . ')');
            }

            return $rel_alias . '.' . $column_name;
        }

        // Recursively process deeper levels

        return $this->createNestedFilterJoins($field_parts, $rel_model, $rel_alias, $type);

    }

    /**
     * Resolve a related field in dot notation to its joined alias and column,
     * creating the necessary joins up to the max_related_depth.
     *
     * @param string $field (Related field in dot notation)
     * @param string $type (Type of field used in exception messages)
     * @return string (alias.column)
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function resolveRelatedField(string $field, string $type): string
    {

        $resolved = $this->createNestedFilterJoins(explode('.', $field), $this, $this->getTableName(), $type);

        if ($resolved === null) {
            throw new InvalidRequestException('Unable to list resource: Invalid ' . $type . ' field (' . $field . ')');
        }

        return $resolved;

    }

    /**
     * Add a WHERE/OR WHERE condition whose value may be supplied by the request.
     *
     * Strict mode is enabled while the condition is added, so the value is always bound as a parameter,
     * even if it looks like a MySQL function (which would otherwise be added to the query as-is).
     * Parameters are bound at execution using the query's own mode, so this does not change how they are bound.
     *
     * Strict mode also requires a valid column name,
     * so columns which are not a valid identifier (or table.column) are added as before.
     *
     * Arrays used with the in and !in operators can only contain scalar or stringable values.
     *
     * @param Query $query
     * @param string $condition (AND or OR)
     * @param string $column
     * @param string $operator
     * @param mixed $value
     * @return void
     * @throws QueryException
     */
    private function whereValue(Query $query, string $condition, string $column, string $operator, mixed $value): void
    {

        if (is_array($value) && in_array($operator, [$query::OPERATOR_IN, $query::OPERATOR_NOT_IN], true)) {

            foreach ($value as $v) {

                if (!is_scalar($v) && !$v instanceof Stringable) {
                    throw new QueryException('Unable to build query: invalid array value for operator (' . $operator . ')');
                }

            }

        }

        $strict = $query->isStrict();

        if (preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*(?:\.[A-Za-z_$][A-Za-z0-9_$]*)?$/', $column) === 1) {
            $query->strict();
        }

        try {

            if ($condition == $query::CONDITION_OR) {
                $query->orWhere($column, $operator, $value);
            } else {
                $query->where($column, $operator, $value);
            }

            $this->condition_count++;

        } finally {
            $query->strict($strict);
        }

    }

    /**
     * Is field a binary field?
     * Related fields must be resolved to their joined alias (alias.column).
     *
     * @param string $field
     * @return bool
     */
    private function isBinaryField(string $field): bool
    {

        if (str_contains($field, '.')) {

            [$alias, $column] = explode('.', $field, 2);

            return isset($this->join_alias_models[$alias]) && in_array($column, $this->join_alias_models[$alias]->binary_fields);

        }

        return in_array($field, $this->binary_fields);

    }

    /**
     * Convert UUID(s) used to filter a binary field to binary.
     *
     * Values of the in and !in operators are returned as an array,
     * since a binary value may contain a comma.
     *
     * @param int|string $operator
     * @param mixed $value
     * @return mixed
     */
    private function filterValueToBinary(int|string $operator, mixed $value): mixed
    {

        if (in_array($operator, [Query::OPERATOR_NULL, Query::OPERATOR_NOT_NULL], true)) {
            return $value; // Not a UUID ("true" or "false")
        }

        if (in_array($operator, [Query::OPERATOR_IN, Query::OPERATOR_NOT_IN], true)) {

            if (is_string($value)) {
                $value = explode(',', $value);
            }

            if (is_array($value)) {
                return array_map(fn(mixed $v): mixed => is_string($v) ? $this->uuidToBinary($v) : $v, $value);
            }

        }

        return is_string($value) ? $this->uuidToBinary($value) : $value;

    }

    /**
     * Add field(s) to list query.
     *
     * @param Query $query
     * @param ResourceModel $model
     * @param array<mixed> $fields
     * @param string $column
     * @param string|null $alias
     * @return void
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function selectListFields(Query $query, ResourceModel $model, array $fields, string $column = '', ?string $alias = null): void
    {

        foreach ($fields as $field) {

            if (!is_string($field)) {
                throw new InvalidRequestException('Unable to list resource: Invalid field format');
            }

            if (str_contains($field, '.')) { // Related

                if (count(explode('.', $field)) > $this->max_related_depth) {
                    throw new InvalidRequestException('Unable to list resource: Request exceeds maximum related field depth (' . $this->max_related_depth . ')');
                }

                $field_exp = explode('.', $field, 2);

                if ($field_exp[0] == '*') { // *.x

                    foreach ($model->allowed_fields_read as $allowed) {

                        if (str_starts_with($field_exp[1], '*') && isset($model->related_fields[$allowed])) { // Related

                            $rel_model = $this->getRelatedModel($model->related_fields[$allowed]);

                            // Allow recursive joins
                            $join_from_table = is_string($alias) ? $alias : $model->getTableName();
                            $rel_alias = $this->getOrCreateJoinAlias($model, $join_from_table, $allowed);

                            $this->selectListFields($query, $rel_model, [$field_exp[1]], ltrim($column . '.' . $allowed, '.'), $rel_alias);

                        } else {

                            $this->addListField($column, $allowed);

                            if ($model::class === $this::class && !is_string($alias)) {
                                $query->select([$allowed]);
                            } else { // Prefix

                                $sel_table = $model->table_name;

                                if (is_string($alias)) {
                                    $sel_table = $alias;
                                }

                                $query->select($sel_table . '.' . $allowed . " AS '" . $this->getPrefixedField($model->table_name, $allowed, $column) . "'");

                            }

                        }

                    }

                } else if (isset($model->related_fields[$field_exp[0]]) && in_array($field_exp[0], $model->allowed_fields_read)) {

                    $rel_model = $this->getRelatedModel($model->related_fields[$field_exp[0]]);

                    // Allow recursive joins
                    $join_from_table = is_string($alias) ? $alias : $model->getTableName();
                    $rel_alias = $this->getOrCreateJoinAlias($model, $join_from_table, $field_exp[0]);

                    $this->selectListFields($query, $rel_model, [$field_exp[1]], ltrim($column . '.' . $field_exp[0], '.'), $rel_alias);

                } else {
                    throw new InvalidRequestException('Unable to list resource: Invalid related field (' . $field . ')');
                }

            } else { // This model

                if ($field == '*') {

                    foreach ($model->allowed_fields_read as $allowed) {
                        $this->addListField($column, $allowed);
                    }

                    if ($model::class === $this::class && !is_string($alias)) { // No prefix needed
                        $query->select($model->allowed_fields_read);
                    } else { // Prefix

                        $sel_table = $model->table_name;

                        foreach ($model->allowed_fields_read as $allowed) {

                            if (is_string($alias)) {
                                $sel_table = $alias;
                            }

                            $query->select($sel_table . '.' . $allowed . " AS '" . $this->getPrefixedField($model->table_name, $allowed, $column) . "'");

                        }

                        $this->filterSoftDeletedRelatedFields($query, $model, $sel_table);

                    }

                } else if (str_contains($field, '->')) {

                    $json_field = explode('->', $field, 2);

                    // Protect against SQL injection by validating JSON keys

                    if (preg_match('/^[A-Za-z0-9_$]+(?:->[A-Za-z0-9_$]+)+$/', $field) !== 1
                        || !in_array($json_field[0], $model->allowed_fields_read)) {

                        if ($column == '') {
                            $field = $json_field[0];
                        } else {
                            $field = $column . '.' . $json_field[0];
                        }

                        throw new InvalidRequestException('Unable to list resource: Invalid field (' . $field . ')');
                    }

                    $this->addListField($column, $field);

                    if ($model::class === $this::class && !is_string($alias)) { // No prefix needed
                        $query->select($field);
                    } else {

                        $sel_table = $model->table_name;

                        if (is_string($alias)) {
                            $sel_table = $alias;
                        }

                        $query->select($sel_table . '.' . $field . " AS '" . $this->getPrefixedField($model->table_name, $field, $column) . "'");

                        $this->filterSoftDeletedRelatedFields($query, $model, $sel_table);

                    }

                } else if (in_array($field, $model->allowed_fields_read)) {

                    $this->addListField($column, $field);

                    if ($model::class === $this::class && !is_string($alias)) { // No prefix needed
                        $query->select($field);
                    } else {

                        $sel_table = $model->table_name;

                        if (is_string($alias)) {
                            $sel_table = $alias;
                        }

                        $query->select($sel_table . '.' . $field . " AS '" . $this->getPrefixedField($model->table_name, $field, $column) . "'");

                        $this->filterSoftDeletedRelatedFields($query, $model, $sel_table);

                    }

                } else {

                    if ($column != '') {
                        $field = $column . '.' . $field;
                    }

                    throw new InvalidRequestException('Unable to list resource: Invalid field (' . $field . ')');
                }

            }

        }

    }

    /**
     * Fields selected by the list() query, using dot notation for related fields
     * and -> for JSON fields.
     *
     * @var array<string>
     */
    private array $list_fields = [];

    /**
     * Add field to the fields selected by the list() query.
     *
     * @param string $column (Related column prefix, or empty for this model)
     * @param string $field
     * @return void
     */
    private function addListField(string $column, string $field): void
    {
        $this->list_fields[] = ltrim($column . '.' . $field, '.');
    }

    private bool $condition_opened = false;

    /**
     * Number of conditions added using whereValue.
     * Used to identify filter groups which do not add any conditions.
     *
     * @var int
     */
    private int $condition_count = 0;

    /**
     * Reset the state used to build the list() query.
     *
     * @return void
     */
    private function resetListState(): void
    {
        $this->list_joins = [];
        $this->joined_tables = [];
        $this->join_alias_models = [];
        $this->join_count = 0;
        $this->soft_deleted_models = [];
        $this->list_fields = [];
        $this->condition_opened = false;
        $this->condition_count = 0;
    }

    /**
     * Was the exception caused by a value which is not valid for the column it is compared to?
     *
     * All other database errors (e.g. connection, deadlock, unknown column) are not caused by the request.
     *
     * @param PDOException $e
     * @return bool
     */
    private function isInvalidValueException(PDOException $e): bool
    {

        // SQLSTATE class 22 = data exception

        if (str_starts_with((string)($e->errorInfo[0] ?? ''), '22')) {
            return true;
        }

        // MySQL errors which use the general SQLSTATE (HY000)

        return in_array($e->errorInfo[1] ?? null, [
            1525, // Incorrect DATE, DATETIME or TIMESTAMP value
            3854, // Cannot convert string between character sets
            3988 // Conversion between collations is impossible
        ], true);

    }

    /**
     * @param Query $query
     * @param array<mixed> $filters
     * @param string $condition
     * @return void
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function filterListFields(Query $query, array $filters, string $condition): void
    {

        $conditions = [
            $query::CONDITION_AND,
            $query::CONDITION_OR
        ];

        foreach ($filters as $filter) {

            if (!is_array($filter)) {
                throw new InvalidRequestException('Unable to list resource: Invalid filter format');
            }

            foreach ($filter as $field => $val) {

                $join_found = false;

                if (str_contains($field, '.')) {

                    // Handle related filters up to max_related_depth
                    $field = $this->resolveRelatedField($field, 'filter');
                    $join_found = true;

                }

                if (!in_array(strtoupper(ltrim($field, '_')), $conditions)) {

                    if ($join_found === false && !in_array($field, $this->allowed_fields_read)) {
                        throw new InvalidRequestException('Unable to list resource: Invalid filter field (' . $field . ')');
                    }

                    $this->condition_opened = false;

                    if (!is_array($val)) {
                        throw new InvalidRequestException('Unable to list resource: Invalid filter value');
                    }

                    foreach ($val as $operator => $value) {

                        // $field = field, $operator = operator, $value = value

                        // Convert UUID to binary for binary fields

                        if ($this->isBinaryField($field)) {
                            $value = $this->filterValueToBinary($operator, $value);
                        }

                        try {

                            $this->whereValue($query, strtoupper(ltrim($condition, '_')), $field, $operator, $value);

                        } catch (QueryException) {
                            throw new InvalidRequestException('Unable to list resource: Invalid filter definition for field (' . $field . ')');
                        }

                    }

                } else {

                    // $field = condition, $val = array

                    $condition_count = $this->condition_count;

                    if ($this->condition_opened === true) { // where/orWhere

                        $this->condition_opened = false;

                        if (!is_array($val)) {
                            throw new InvalidRequestException('Unable to list resource: Invalid filter condition definition for field (' . $field . ')');
                        }

                        foreach ($val as $definitions) {

                            if (!is_array($definitions)) {
                                throw new InvalidRequestException('Unable to list resource: Invalid filter condition value for field (' . $field . ')');
                            }

                            foreach ($definitions as $col => $definition) {

                                // $field = condition

                                if (!is_array($definition)) {
                                    throw new InvalidRequestException('Unable to list resource: Invalid filter definition value for field (' . $field . ')');
                                }

                                $resolved_col = $col;

                                if (str_contains($col, '.')) {

                                    // Handle related filters up to max_related_depth
                                    $resolved_col = $this->resolveRelatedField($col, 'filter');

                                } else if (!in_array($col, $this->allowed_fields_read)) {
                                    throw new InvalidRequestException('Unable to list resource: Invalid filter field (' . $col . ')');
                                }

                                foreach ($definition as $operator => $v) {

                                    // Convert UUID to binary for binary fields

                                    if ($this->isBinaryField($resolved_col)) {
                                        $v = $this->filterValueToBinary($operator, $v);
                                    }

                                    try {

                                        $this->whereValue($query, strtoupper(ltrim($field, '_')), $resolved_col, $operator, $v);

                                    } catch (QueryException) {
                                        throw new InvalidRequestException('Unable to list resource: Invalid filter definition for field (' . $field . ')');
                                    }

                                }

                            }

                        }

                    } else { // Start group

                        $this->condition_opened = true;

                        try {
                            $query->startGroup(strtoupper(ltrim($field, '_')));
                        } catch (QueryException) {
                            throw new InvalidRequestException('Unable to list resource: Invalid filter group condition');
                        }

                        if (!is_array($val)) {
                            throw new InvalidRequestException('Unable to list resource: Invalid filter group condition');
                        }

                        $this->filterListFields($query, $val, $field);

                        $query->endGroup();

                        $this->condition_opened = false;

                    }

                    if ($this->condition_count === $condition_count) { // Would create an invalid query
                        throw new InvalidRequestException('Unable to list resource: Empty filter group (' . $field . ')');
                    }

                }

            }

        }

    }

    /**
     * Add case-insensitive search to list query.
     *
     * @param Query $query
     * @param string $search
     * @return void
     * @throws UnexpectedException
     */
    private function searchListFields(Query $query, string $search): void
    {

        if ($search !== '') {

            if (!empty($this->search_fields)) {
                $search_fields = $this->search_fields;
            } else {
                $search_fields = $this->allowed_fields_read;
            }

            try {
                $query->startGroup($query::CONDITION_AND);
            } catch (QueryException) {
                throw new UnexpectedException('Unable to list resource: Error performing search');
            }

            foreach ($search_fields as $field) {

                // Skip binary UUID fields as they cannot be searched using LIKE

                if (in_array($field, $this->binary_fields)) {
                    continue;
                }

                try {

                    /*
                     * Allow case-insensitive search of JSON fields
                     *
                     * The search is wrapped in % so it is always bound as a parameter,
                     * and never added to the query as a MySQL function.
                     * This does not change the results, as %% matches the same as %.
                     */

                    $query->orWhere('LOWER(' . $field . ')', $query::OPERATOR_HAS_INSENSITIVE, '%' . strtolower($search) . '%');

                } catch (QueryException) {
                    throw new UnexpectedException('Unable to list resource: Invalid search operator');
                }

            }

            $query->endGroup();

        }

    }

    /**
     * Add sort/ORDER BY to list query.
     *
     * @param Query $query
     * @param array<mixed> $fields
     * @return void
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function sortListFields(Query $query, array $fields): void
    {

        if (empty($fields)) {

            $query->orderBy([$this->primary_key]);

        } else {

            $resolved_fields = [];

            foreach ($fields as $v) {

                if (!is_string($v)) {
                    throw new InvalidRequestException('Unable to list resource: Invalid sort field format');
                }

                $prefix = '';

                if (str_starts_with($v, '-') || str_starts_with($v, '+')) {
                    $prefix = $v[0];
                    $v = substr($v, 1);
                }

                if (str_contains($v, '.')) {

                    // Handle related sort up to max_related_depth
                    $resolved_fields[] = $prefix . $this->resolveRelatedField($v, 'sort');

                } else {

                    if (!in_array($v, $this->allowed_fields_read)) {
                        throw new InvalidRequestException('Unable to list resource: Invalid sort field (' . $prefix . $v . ')');
                    }

                    $resolved_fields[] = $prefix . $v;

                }

            }

            $query->orderBy($resolved_fields);

        }

    }

    /**
     * Add GROUP BY to list query.
     *
     * @param Query $query
     * @param array<mixed> $fields
     * @return void
     * @throws InvalidRequestException
     */
    private function groupListFields(Query $query, array $fields): void
    {

        if (!empty($fields)) {

            foreach ($fields as $v) {

                if (!is_string($v)) {
                    throw new InvalidRequestException('Unable to list resource: Invalid group field format');
                }

                if (!in_array($v, $this->allowed_fields_read)) {
                    throw new InvalidRequestException('Unable to list resource: Invalid group field (' . $v . ')');
                }

            }

            $query->groupBy($fields);

        }

    }

    /**
     * Add LIMIT to list query.
     *
     * @param Query $query
     * @param int|null $limit
     * @return int|null (Defined limit: null = no limit)
     * @throws InvalidRequestException
     */
    private function limitList(Query $query, int|null $limit): int|null
    {

        $return = null; // No limit

        if ($limit == -1) {

            /*
             * If $max_limit = -1,
             * there is no limit to apply to the query (fetch all)
             */

            if ($this->max_limit > -1) {
                $query->limit($this->max_limit);
                $return = $this->max_limit;
            }

        } else if (is_int($limit)) {

            if ($this->max_limit == -1 || $this->max_limit >= $limit) {

                $query->limit($limit);
                $return = $limit;

            } else {
                throw new InvalidRequestException('Unable to list resource: Limit (' . $limit . ') exceeds maximum limit (' . $this->max_limit . ')');
            }

        } else { // $limit is NULL

            $query->limit($this->default_limit);
            $return = $this->default_limit;

        }

        return $return;

    }

    /**
     * Add page pagination to list query.
     *
     * @param Query $query
     * @param QueryParserInterface $parser
     * @param int|null $limit
     * @return void
     */
    private function paginateList(Query $query, QueryParserInterface $parser, int|null $limit): void
    {

        if ($parser->getPaginationMethod() == $parser::PAGINATION_PAGE && is_int($limit)) { // Limit must be supplied for offset
            $query->offset($limit * ($parser->getPage() - 1));
        }

    }

    /**
     * Add cursor pagination and sort/ORDER BY to list query.
     *
     * Cursors follow the sort order: "after" lists the resources which follow the cursor,
     * and "before" lists the resources which precede it.
     *
     * The resources closest to a "before" cursor are at the end of the sorted list,
     * so they are queried in reverse order. The results must then be reversed to restore the sort order.
     *
     * @param Query $query
     * @param QueryParserInterface $parser
     * @param int|null $limit
     * @return bool (Results must be reversed)
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function paginateListByCursor(Query $query, QueryParserInterface $parser, int|null $limit): bool
    {

        $descending = $this->isCursorSortDescending($parser->getSort());
        $method = $parser->getPaginationMethod();
        $reverse = $method === $parser::PAGINATION_BEFORE;

        if ($reverse) {
            $descending = !$descending;
        }

        $query->orderBy([($descending ? '-' : '') . $this->cursor_field]);

        if (in_array($method, [$parser::PAGINATION_BEFORE, $parser::PAGINATION_AFTER], true)) {

            $value = $this->decodeCursor($reverse ? $parser->getBeforeCursor() : $parser->getAfterCursor(), $method);

            try {
                $this->whereValue($query, $query::CONDITION_AND, $this->cursor_field, $descending ? $query::OPERATOR_LESS_THAN : $query::OPERATOR_GREATER_THAN, $value);
            } catch (QueryException) { // Only thrown when an invalid operator is used
                throw new UnexpectedException('Unable to list resource: Error applying ' . $method . ' cursor');
            }

        }

        if (is_int($limit)) {
            $query->limit($limit + 1); // One more than the limit, to know if more results exist
        }

        return $reverse;

    }

    /**
     * Is a field of this model returned by the requested fields?
     *
     * If $fields is empty (no fields were requested),
     * all readable fields are returned (see getListFields).
     *
     * @param array<mixed> $fields (Requested fields)
     * @param string $field
     * @return bool
     */
    private function isListFieldRequested(array $fields, string $field): bool
    {

        if (empty($fields)) {
            return true;
        }

        foreach ($fields as $requested) {
            if ($requested == $field || (is_string($requested) && str_starts_with($requested, '*'))) {
                return true;
            }
        }

        return false;

    }

    /**
     * Get fields which are selected when listing resources, but are removed if not requested.
     *
     * The cursor field is required for cursor pagination.
     * The primary key is required for the orm.resource.read event,
     * and is not added when grouping, since it may not be selectable in a grouped query,
     * and the event is not executed for grouped results.
     *
     * @param QueryParserInterface $parser
     * @return array<string>
     */
    private function getRequiredListFields(QueryParserInterface $parser): array
    {

        $required = [$this->cursor_field];

        if (empty($parser->getGroup())) {
            $required[] = $this->primary_key;
        }

        return array_values(array_unique(array_filter($required, function (string $field) use ($parser): bool {
            return !$this->isListFieldRequested($parser->getFields(), $field);
        })));

    }

    /**
     * Functions to perform after a resources is listed.
     *
     * - Convert binary UUID fields to UUID strings
     * - Convert JSON fields to dot notation
     * - Process related fields with the related model
     * - Filter through the onRead method of the model the resource belongs to
     *
     * @param ResourceModel $model
     * @param array<mixed> $resource
     * @return array<mixed>
     * @throws UnexpectedException
     */
    private function postListFunctions(ResourceModel $model, array $resource): array
    {

        // Convert binary UUID fields to UUID strings

        $resource = $model->binaryToUuidFields($resource);

        foreach ($resource as $col => $value) {

            /*
             * JSON fields
             */

            if (str_contains($col, '->')) {

                // Convert to dot notation

                $dot_col = str_replace('->', '.', $col);
                unset($resource[$col]);
                Arr::set($resource, $dot_col, $value);

            }

            /*
             * Related fields
             */

            if (is_array($value)
                && isset($model->related_fields[$col])
                && isset($this->resource_instances[$model->related_fields[$col]])) {

                $rel_model = $this->resource_instances[$model->related_fields[$col]];

                // Keep checking levels until no more related resources exist

                $resource[$col] = $this->postListFunctions($rel_model, $value);

            }

        }

        // Filter through the onRead method of the model the resource belongs to

        return $model->onRead($resource);

    }

    /**
     * Ensure required fields (see getRequiredListFields) are always added.
     * If no fields are specified, all readable fields will be returned.
     *
     * @param QueryParserInterface $parser
     * @return array<mixed>
     */
    private function getListFields(QueryParserInterface $parser): array
    {

        $fields = $parser->getFields();

        if (empty($fields)) {
            return $this->allowed_fields_read;
        }

        return array_merge($fields, $this->getRequiredListFields($parser));

    }

    /*
     * |--------------------------------------------------------------------------
     * | End list-related methods
     * |--------------------------------------------------------------------------
     */

    /**
     * Function which has begun.
     *
     * @var string
     */
    private string $has_begun = '';

    /**
     * Called before any actionable method is executed.
     *
     * Protected visibility for use in traits.
     *
     * Exceptions thrown by onBegin() are not caught,
     * and are thrown after the model's state is reset.
     *
     * @param string $function (Name of function)
     * @return void
     */
    protected function doBegin(string $function): void
    {
        if ($this->has_begun == '') {
            $this->has_begun = $function;
            $this->timed_function = $function;
            $this->ormService->startProcessing();

            $began = false;

            try {
                $this->onBegin($function);
                $began = true;
            } finally {
                if ($began === false) { // Actions call doBegin before their try/finally block
                    $this->doReset($function);
                }
            }

        }
    }

    /**
     * Function whose processing time is being timed.
     *
     * @var string
     */
    private string $timed_function = '';

    /**
     * Is doComplete in progress?
     *
     * @var bool
     */
    private bool $is_completing = false;

    /**
     * Stop timing the processing time of a function.
     * Has no effect if the function is not being timed.
     *
     * @param string $function
     * @return void
     */
    private function stopProcessing(string $function): void
    {
        if ($this->timed_function === $function) {
            $this->timed_function = '';
            $this->ormService->stopProcessing();
        }
    }

    /**
     * Called after any actionable method is executed.
     *
     * Protected visibility for use in traits.
     *
     * @param string $function (Name of function)
     * @return void
     */
    protected function doComplete(string $function): void
    {
        if ($this->has_begun == $function) {

            $this->is_completing = true;

            try {
                $this->doReset($function);
                $this->onComplete($function); // Included in processing time
            } finally {
                $this->is_completing = false;
                $this->stopProcessing($function);
            }

        }
    }

    /**
     * Called when any actionable method exits, including when an exception is thrown.
     * Resets the state set by doBegin without calling onComplete.
     * Has no effect if doComplete was already called.
     *
     * Protected visibility for use in traits.
     *
     * @param string $function (Name of function)
     * @return void
     */
    protected function doReset(string $function): void
    {
        if ($this->has_begun == $function) {

            if ($this->getSoftDeletes($this) !== null && method_exists($this, 'resetTrashedFilters')) {
                $this->resetTrashedFilters();
            }

            $this->has_begun = '';
        }

        // When called by doComplete, timing is stopped after onComplete

        if ($this->is_completing === false) {
            $this->stopProcessing($function);
        }
    }

    /**
     * Does this model use the SoftDeletes trait?
     *
     * @var bool|null
     */
    private ?bool $uses_soft_deletes = null;

    /**
     * Get the soft delete field and trashed filters of a model which uses the SoftDeletes trait.
     *
     * @param ResourceModel $model
     * @return array{field: string, only_trashed: bool, with_trashed: bool}|null (Null if the SoftDeletes trait is not used)
     */
    private function getSoftDeletes(ResourceModel $model): ?array
    {

        if ($model->uses_soft_deletes === null) {
            $model->uses_soft_deletes = in_array(SoftDeletes::class, Helpers::classUses($model));
        }

        if ($model->uses_soft_deletes === false
            || !method_exists($model, 'getDeletedAtField')
            || !property_exists($model, 'only_trashed')
            || !property_exists($model, 'with_trashed')) {
            return null;
        }

        return [
            'field' => $model->getDeletedAtField(),
            'only_trashed' => $model->only_trashed === true,
            'with_trashed' => $model->with_trashed === true
        ];

    }

    /*
     * |--------------------------------------------------------------------------
     * | Binary UUID Field Helpers
     * |--------------------------------------------------------------------------
     */

    /**
     * Convert UUID strings to binary for binary fields in the given array.
     *
     * @param array<mixed> $fields
     * @return array<mixed>
     */
    private function uuidToBinaryFields(array $fields): array
    {

        foreach ($this->binary_fields as $field) {

            if (isset($fields[$field]) && is_string($fields[$field])) {
                $fields[$field] = $this->uuidToBinary($fields[$field]);
            }

        }

        return $fields;

    }

    /**
     * Convert binary strings to UUID for binary fields in the given array.
     *
     * @param array<mixed> $fields
     * @return array<mixed>
     */
    private function binaryToUuidFields(array $fields): array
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
            return $this->uuidToBinary($primary_key_id);
        }
        return $primary_key_id;
    }

    /**
     * Convert a binary primary key value to UUID if the primary key is a binary field.
     *
     * Protected visibility for use in traits.
     *
     * @param mixed $primary_key_id
     * @return mixed
     */
    protected function primaryKeyFromBinary(mixed $primary_key_id): mixed
    {
        if (in_array($this->primary_key, $this->binary_fields) && is_string($primary_key_id)) {
            return Str::binToUuid($primary_key_id);
        }
        return $primary_key_id;
    }

    /**
     * Convert UUID to 16 byte binary string.
     *
     * Returns an empty string without emitting a PHP warning if the UUID is not hexadecimal.
     *
     * @param string $uuid
     * @return string
     */
    private function uuidToBinary(string $uuid): string
    {

        $hex = str_replace('-', '', $uuid);

        if ($hex === '' || strlen($hex) % 2 !== 0 || !ctype_xdigit($hex)) {
            return '';
        }

        return Str::uuidToBin($uuid);

    }

    /*
     * |--------------------------------------------------------------------------
     * | Actions
     * |--------------------------------------------------------------------------
     */

    /**
     * Filter fields before creating resource.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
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
     * When listing resources, related fields are filtered through the onRead method of the related model,
     * before the resource they belong to.
     *
     * @param array<mixed> $fields
     * @return array<mixed>
     */
    protected function onRead(array $fields): array
    {
        return $fields;
    }

    /**
     * Filter fields before updating resource.
     *
     * @param OrmResource $existing
     * @param array<string, mixed> $fields (Fields to update)
     * @return array<string, mixed>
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
     * @param array<string, mixed> $fields (Updated fields)
     * @return void
     */
    protected function onUpdated(OrmResource $resource, OrmResource $previous, array $fields): void
    {

    }

    /**
     * Filter fields before writing to resource (creating and updating).
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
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
     * Called after any actionable ResourceModel function is executed.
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
     * Get fields which are required when creating resource.
     *
     * @return array<string>
     */
    public function getRequiredFields(): array
    {
        return $this->required_fields;
    }

    /**
     * Get rules for any fields which can be written to the resource.
     *
     * @return array<string, mixed>
     */
    public function getAllowedFieldsWrite(): array
    {
        return $this->allowed_fields_write;
    }

    /**
     * Get fields which can be read from the resource.
     *
     * @return array<string>
     */
    public function getAllowedFieldsRead(): array
    {
        return $this->allowed_fields_read;
    }

    /**
     * Get related fields and the namespaced class of their related ResourceModel.
     *
     * @return array<string, string>
     */
    public function getRelatedFields(): array
    {
        return $this->related_fields;
    }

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

        $this->doBegin(__FUNCTION__);

        try {

            $query = $this->newQuery();
            $query->table($this->table_name)->select($this->primary_key);

            // Trait: SoftDeletes

            $soft_deletes = $this->getSoftDeletes($this);

            if ($soft_deletes !== null) {

                $deleted_at_field = $soft_deletes['field'];

                if ($soft_deletes['only_trashed'] === true) {

                    try {
                        $query->where($deleted_at_field, $query::OPERATOR_NOT_NULL, true);
                    } catch (QueryException) {
                        throw new UnexpectedException('Unable to get count: Error building query');
                    }

                } else if ($soft_deletes['with_trashed'] === false) {

                    try {
                        $query->where($deleted_at_field, $query::OPERATOR_NULL, true);
                    } catch (QueryException) {
                        throw new UnexpectedException('Unable to get count: Error building query');
                    }

                }

            }

            $query = $this->onReading($query);

            /*
             * Query
             */

            $count = $query->aggregate($query::AGGREGATE_COUNT);

            $this->doComplete(__FUNCTION__);

            return (int)$count;

        } finally {
            $this->doReset(__FUNCTION__);
        }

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

        $this->doBegin(__FUNCTION__);

        try {

            // Convert primary key to binary if it's a binary field

            $primary_key_id = $this->primaryKeyToBinary($primary_key_id);

            $query = $this->newQuery();

            try {

                $query->table($this->table_name)
                    ->select($this->primary_key);

                $this->whereValue($query, $query::CONDITION_AND, $this->primary_key, $query::OPERATOR_EQUALS, $primary_key_id);

            } catch (QueryException) {
                throw new UnexpectedException('Unable to query exists: Error building query');
            }

            // Trait: SoftDeletes

            $soft_deletes = $this->getSoftDeletes($this);

            if ($soft_deletes !== null) {

                $deleted_at_field = $soft_deletes['field'];

                if ($soft_deletes['only_trashed'] === true) {

                    try {
                        $query->where($deleted_at_field, $query::OPERATOR_NOT_NULL, true);
                    } catch (QueryException) {
                        throw new UnexpectedException('Unable to query exists: Error building query');
                    }

                } else if ($soft_deletes['with_trashed'] === false) {

                    try {
                        $query->where($deleted_at_field, $query::OPERATOR_NULL, true);
                    } catch (QueryException) {
                        throw new UnexpectedException('Unable to query exists: Error building query');
                    }

                }

            }

            $query = $this->onReading($query);

            /*
             * Query
             */

            $count = $query->aggregate($query::AGGREGATE_COUNT);

            $this->doComplete(__FUNCTION__);

            return $count > 0;

        } finally {
            $this->doReset(__FUNCTION__);
        }

    }

    /**
     * Create new resource.
     *
     * @param array<string, mixed> $fields
     * @return OrmResource
     * @throws AlreadyExistsException
     * @throws DoesNotExistException
     * @throws InvalidFieldException
     * @throws UnexpectedException
     */
    public function create(array $fields): OrmResource
    {

        $this->doBegin(__FUNCTION__);

        try {

            // Required fields

            foreach ($this->required_fields as $field) {
                if (!isset($fields[$field])) {
                    throw new InvalidFieldException('Unable to create resource: Required field (' . $field . ') does not exist');
                }
            }

            // Allowed fields/validation

            $this->validateAllowedFieldsWrite($fields, __FUNCTION__);

            // Related fields

            $this->checkRelatedFieldsExist($fields, __FUNCTION__);

            // Unique fields

            if ($this->is_upsert === false) {

                // Only check uniqueness if the field is not null

                $unique_checks = [];

                foreach ($this->unique_fields as $k => $field) {

                    if (is_string($field)) {

                        if (Arr::get($fields, $field) !== null) {
                            $unique_checks[$k] = [$field => $fields[$field]];
                        }

                    } else if (count(Arr::only($fields, $field)) == count($field)) { // If all unique fields exist

                        $unique_values = Arr::only($fields, $field);

                        if (!in_array(null, $unique_values, true)) {
                            $unique_checks[$k] = $unique_values;
                        }

                    }

                }

                $this->throwIfUniqueExists($unique_checks, null, 'create');

            }

            $fields = $this->onWriting($this->onCreating($fields));

            // Save original primary key before converting to binary (for find())

            $original_pk = $fields[$this->primary_key] ?? null;

            // Convert UUID fields to binary before inserting

            $fields = $this->uuidToBinaryFields($fields);

            // Create

            if ($this->is_upsert === false) {
                $create = $this->ormService->db->insert($this->table_name, $fields, false);
            } else {
                $create = $this->ormService->db->insert($this->table_name, $fields); // Overwrite
            }

            if (!$create) {
                throw new UnexpectedException('Unable to create resource');
            }

            // Use original (non-binary) primary key for find()

            $pk = $original_pk ?? $this->ormService->db->lastInsertId();

            $resource = $this->find($pk);

            $this->onCreated($resource);
            $this->onWritten($resource);

            $this->ormService->events->doEvent('orm.resource.created', $resource);

            $this->doComplete(__FUNCTION__);

            return $resource;

        } finally {
            $this->doReset(__FUNCTION__);
        }

    }

    /**
     * Iterate fields to apply query filter to all values.
     *
     * @param array<mixed> $fields
     * @return array<mixed>
     */
    private function applyQueryFilter(array $fields): array
    {

        foreach ($fields as $key => $value) {

            if (is_array($value)) {

                $fields[$key] = $this->applyQueryFilter($value);

            } else {
                $fields[$key] = $this->ormService->filters->doFilter('orm.query.filter', $value);
            }


        }

        return $fields;

    }

    /**
     * List resources.
     *
     * If resources are listed, and results are not grouped, the orm.resource.read event is executed.
     *
     * @param QueryParserInterface $parser
     * @param bool $list_all (Override any limits to list all existing)
     * @return OrmCollection
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    public function list(QueryParserInterface $parser, bool $list_all = false): OrmCollection
    {

        $this->doBegin(__FUNCTION__);

        try {

            /*
             * Reset (in case a previous list was not completed)
             */

            $this->resetListState();

            $query = $this->newQuery();
            $query->table($this->table_name);

            /*
             * Fields
             */

            $this->selectListFields($query, $this, $this->getListFields($parser));

            /*
             * Filter
             */

            /*
             * Cannot convert the fields to dot notation, since a field may have a dot in the name
             * when referencing a related field.
             *
             * Using applyQueryFilter to keep iterating the array until the value is reached.
             */

            $fields = $this->applyQueryFilter($parser->getFilter());

            $this->filterListFields($query, $fields, $query::CONDITION_AND);

            /*
             * Sort
             */

            $is_cursor = $this->isCursorPagination($parser);

            if (!$is_cursor) { // Cursor pagination defines its own sort
                $this->sortListFields($query, $parser->getSort());
            }

            $joins = $this->list_joins;

            foreach ($joins as $table => $cols) {
                foreach ($cols as $col1 => $col2) {
                    $query->leftJoin($table, $col1, $col2);
                }
            }

            /*
             * Trait: SoftDeletes
             */

            $soft_deletes = $this->getSoftDeletes($this);

            if ($soft_deletes !== null) {

                $deleted_at_field = $soft_deletes['field'];

                if ($soft_deletes['only_trashed'] === true) {

                    try {
                        $query->where($deleted_at_field, $query::OPERATOR_NOT_NULL, true);
                    } catch (QueryException) {
                        throw new InvalidRequestException('Unable to list resource: Invalid filter for only trashed soft delete field (' . $deleted_at_field . ')');
                    }

                } else if ($soft_deletes['with_trashed'] === false) {

                    try {
                        $query->where($deleted_at_field, $query::OPERATOR_NULL, true);
                    } catch (QueryException) {
                        throw new InvalidRequestException('Unable to list resource: Invalid filter for soft delete field (' . $deleted_at_field . ')');
                    }

                }

            }

            /*
             * Search (case-insensitive)
             */

            $this->searchListFields($query, $parser->getSearch());

            /*
             * Group
             */

            $this->groupListFields($query, $parser->getGroup());

            /*
             * Limit
             */

            if ($list_all === false) {
                $limit = $this->limitList($query, $parser->getLimit());
            } else {
                $limit = null;
            }

            /*
             * Pagination
             */

            $this->paginateList($query, $parser, $limit);

            $reverse = $is_cursor && $this->paginateListByCursor($query, $parser, $limit);

            $query = $this->onReading($query);

            $list_fields = $this->list_fields;

            /*
             * Reset
             */

            $this->resetListState();

            /*
             * Query
             */

            try {
                $get = $query->get();
            } catch (PDOException $e) {

                if ($this->isInvalidValueException($e)) {
                    throw new InvalidRequestException('Unable to list resource: Invalid filter, search or cursor value', 0, $e);
                }

                throw new UnexpectedException('Unable to list resource: Database error', 0, $e);

            }

            /*
             * Cursor pagination queries one more than the limit, and "before" cursors query in reverse order.
             * The extra resource is always the furthest from the cursor, so it is removed before reversing.
             */

            $has_more = false;

            if ($is_cursor && is_int($limit) && count($get) > $limit) {
                $has_more = true;
                $get = array_slice($get, 0, $limit);
            }

            if ($reverse) {
                $get = array_reverse($get);
            }

            /*
             * Cursors use the unmodified database values,
             * since the cursor field may be removed or altered by postListFunctions.
             */

            $cursors = [
                'first' => null,
                'last' => null
            ];

            if (!empty($get)) {
                $cursors['first'] = $get[array_key_first($get)][$this->cursor_field] ?? null;
                $cursors['last'] = $get[array_key_last($get)][$this->cursor_field] ?? null;
            }

            /*
             * Response
             */

            $remove_fields = $this->getRequiredListFields($parser);
            $read_ids = [];

            foreach ($get as $k => $v) {

                /*
                 * Undot related fields (convert to array), keeping the column order.
                 * Related fields are prefixed with column names.
                 */

                $row = [];

                foreach ((array)$v as $col => $value) {

                    if (is_string($col) && str_contains($col, '.')) {
                        Arr::set($row, $col, $value);
                    } else {
                        $row[$col] = $value;
                    }

                }

                if (array_key_exists($this->primary_key, $row)) {
                    $read_ids[] = $this->primaryKeyFromBinary($row[$this->primary_key]);
                }

                // Remove required fields if not requested

                foreach ($remove_fields as $remove_field) {
                    unset($row[$remove_field]);
                }

                $get[$k] = $this->postListFunctions($this, $row);

            }

            /*
             * Only when listed directly, and resources were read.
             * Grouped results do not represent individual resources.
             */

            if ($this->has_begun === __FUNCTION__ && !empty($read_ids) && empty($parser->getGroup())) {

                // Queried fields, excluding required fields which were not requested

                $read_fields = array_values(array_unique(array_diff($list_fields, $remove_fields)));

                $this->ormService->events->doEvent('orm.resource.read', $this, $read_ids, $read_fields);
            }

            $this->doComplete(__FUNCTION__);

            return new OrmCollection($this, $query, $parser, $get, $this->cursor_field, $limit, $cursors, $has_more);

        } finally {
            $this->doReset(__FUNCTION__);
        }

    }

    /**
     * Get entire resource.
     *
     * If successful, the orm.resource.read event is executed,
     * unless read by another method of this model.
     *
     * @param mixed $primary_key_id
     * @param array<mixed> $fields (Fields to read, or empty for all readable)
     * @return array<mixed>
     * @throws DoesNotExistException
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    public function read(mixed $primary_key_id, array $fields = []): array
    {

        $this->doBegin(__FUNCTION__);

        try {

            if (empty($fields)) {

                $select = $this->allowed_fields_read;

            } else {

                foreach ($fields as $field) {

                    if (!is_string($field)) {
                        throw new InvalidRequestException('Unable to read resource: Invalid field format');
                    }

                    if (!in_array($field, $this->allowed_fields_read)) {
                        throw new InvalidRequestException('Unable to read resource: Invalid field (' . $field . ')');
                    }

                }

                $select = $fields;

            }

            $read_id = $primary_key_id;

            // Convert primary key to binary if it's a binary field

            $primary_key_id = $this->primaryKeyToBinary($primary_key_id);

            try {

                $query = $this->newQuery();
                $query->table($this->table_name)
                    ->select($select);

                $this->whereValue($query, $query::CONDITION_AND, $this->primary_key, $query::OPERATOR_EQUALS, $primary_key_id);

            } catch (QueryException) {
                throw new UnexpectedException('Unable to read resource: Error building query');
            }

            // Trait: SoftDeletes

            $soft_deletes = $this->getSoftDeletes($this);

            if ($soft_deletes !== null) {

                $deleted_at_field = $soft_deletes['field'];

                if ($soft_deletes['only_trashed'] === true) {

                    try {
                        $query->where($deleted_at_field, $query::OPERATOR_NOT_NULL, true);
                    } catch (QueryException) {
                        throw new UnexpectedException('Unable to read resource: Error building query');
                    }

                } else if ($soft_deletes['with_trashed'] === false) {

                    try {
                        $query->where($deleted_at_field, $query::OPERATOR_NULL, true);
                    } catch (QueryException) {
                        throw new UnexpectedException('Unable to read resource: Error building query');
                    }

                }

            }

            $query = $this->onReading($query);

            /*
             * Query
             */

            $resource = $query->row();

            if (!is_array($resource) || empty($resource)) {
                throw new DoesNotExistException('Resource does not exist');
            }

            // Convert binary UUID fields to UUID strings

            $resource = $this->binaryToUuidFields($resource);

            $resource = $this->onRead($resource);

            // Only when read directly (including via find), not when read by another method

            if ($this->has_begun === __FUNCTION__ || $this->has_begun === 'find') {
                $this->ormService->events->doEvent('orm.resource.read', $this, [$read_id], array_values($select));
            }

            $this->doComplete(__FUNCTION__);

            return $resource;

        } finally {
            $this->doReset(__FUNCTION__);
        }

    }

    /**
     * Return OrmResource instance for a single resource.
     *
     * If successful, the orm.resource.read event is executed,
     * unless called by another method of this model.
     *
     * Exceptions are thrown by the OrmResource constructor.
     *
     * @param mixed $primary_key_id
     * @return OrmResource
     * @throws DoesNotExistException
     * @throws UnexpectedException
     * @noinspection PhpDocRedundantThrowsInspection
     */
    public function find(mixed $primary_key_id): OrmResource
    {
        $this->doBegin(__FUNCTION__);

        try {

            $resource = new OrmResource($this, $primary_key_id);
            $this->doComplete(__FUNCTION__);
            return $resource;

        } finally {
            $this->doReset(__FUNCTION__);
        }

    }

    /**
     * Replicate existing resource.
     *
     * @param mixed $primary_key_id (Resource to replicate)
     * @param array<string, mixed> $fields (Overwrite existing field values)
     * @return OrmResource
     * @throws AlreadyExistsException
     * @throws DoesNotExistException
     * @throws InvalidFieldException
     * @throws UnexpectedException
     */
    public function replicate(mixed $primary_key_id, array $fields = []): OrmResource
    {

        $this->doBegin(__FUNCTION__);

        try {

            $this->validateAllowedFieldsWrite($fields, __FUNCTION__);

            // Only keep allowed fields to write

            try {
                $existing = Arr::only($this->read($primary_key_id), array_keys($this->allowed_fields_write));
            } catch (InvalidRequestException) {
                throw new UnexpectedException('Unable to replicate resource: Error reading existing resource');
            }

            // Merge with new field values

            $resource = $this->create(array_merge($existing, $fields));

            $this->doComplete(__FUNCTION__);

            return $resource;

        } finally {
            $this->doReset(__FUNCTION__);
        }

    }

    /**
     * Update existing resource.
     *
     * @param mixed $primary_key_id
     * @param array<string, mixed> $fields
     * @return OrmResource
     * @throws AlreadyExistsException
     * @throws DoesNotExistException
     * @throws InvalidFieldException
     * @throws UnexpectedException
     */
    public function update(mixed $primary_key_id, array $fields): OrmResource
    {

        $this->doBegin(__FUNCTION__);

        try {

            // Check exists

            $previous = $this->find($primary_key_id);

            // Allowed fields/validation

            $this->validateAllowedFieldsWrite($fields, __FUNCTION__);

            // Related fields

            $this->checkRelatedFieldsExist($fields, __FUNCTION__);

            // Unique fields

            // Only check uniqueness if the field is not null

            $unique_checks = [];

            foreach ($this->unique_fields as $k => $field) {

                if (is_string($field)) {

                    if (Arr::get($fields, $field) !== null) {
                        $unique_checks[$k] = [$field => $fields[$field]];
                    }

                } else if (!empty(Arr::only($fields, $field))) { // If any exist

                    $uniques = Arr::only(array_merge($previous->read(), $fields), $field);
                    $uniques = array_filter($uniques, fn($value) => !is_null($value)); // Unique fields not null

                    if (count($uniques) == count($field)) { // If non-null values exist for all unique fields
                        $unique_checks[$k] = $uniques;
                    }

                }

            }

            $this->throwIfUniqueExists($unique_checks, $primary_key_id, 'update');

            $fields = $this->onWriting($this->onUpdating($previous, $fields));

            // Convert primary key to binary for binary fields

            $pk_for_update = $this->primaryKeyToBinary($primary_key_id);

            // Update (convert UUID fields to binary before updating)

            $this->ormService->db->update($this->table_name, $this->uuidToBinaryFields($fields), [
                $this->primary_key => $pk_for_update
            ]);

            $resource = $this->find($primary_key_id);

            $this->onUpdated($resource, $previous, $fields);
            $this->onWritten($resource);

            $this->ormService->events->doEvent('orm.resource.updated', $resource, $previous, $fields);

            $this->doComplete(__FUNCTION__);

            return $resource;

        } finally {
            $this->doReset(__FUNCTION__);
        }

    }

    private bool $is_upsert = false;

    /**
     * Upsert resource.
     *
     * This will create a new resource, or update a resource if one with matching unique field values already exist.
     * A DoesNotExistException will be thrown if the resource is soft-deleted and the methods
     * withTrashed or onlyTrashed are not used.
     *
     * @param array<string, mixed> $fields
     * @return OrmResource
     * @throws DoesNotExistException
     * @throws InvalidFieldException
     * @throws UnexpectedException
     */
    public function upsert(array $fields): OrmResource
    {

        $this->doBegin(__FUNCTION__);

        try {

            $this->is_upsert = true;

            try {
                $resource = $this->create($fields);
            } catch (AlreadyExistsException) {
                throw new UnexpectedException('Unexpected error upserting resource');
            }

            $this->is_upsert = false;

            $this->doComplete(__FUNCTION__);

            return $resource;

        } finally {
            $this->is_upsert = false;
            $this->doReset(__FUNCTION__);
        }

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

        $this->doBegin(__FUNCTION__);

        try {

            try {
                $resource = $this->find($primary_key_id);
            } catch (DoesNotExistException) {
                $this->doComplete(__FUNCTION__);
                return false;
            }

            $this->onDeleting($resource);

            // Convert primary key to binary for binary fields

            $pk_for_delete = $this->primaryKeyToBinary($primary_key_id);

            // Trait: SoftDeletes

            $soft_deletes = $this->getSoftDeletes($this);

            if ($soft_deletes !== null) {

                $deleted_at_field = $soft_deletes['field'];

                $deleted_at_value = date('Y-m-d H:i:s');

                /*
                 * Must bypass the field validations used in the update() method
                 */

                $updated = $this->ormService->db->update($this->table_name, [
                    $deleted_at_field => $deleted_at_value
                ], [
                    $this->primary_key => $pk_for_delete
                ]);

                if ($updated) {

                    if (method_exists($this, 'onTrashed')) {
                        $this->onTrashed($resource);
                    }

                    $this->ormService->events->doEvent('orm.resource.trashed', $resource);
                    $this->doComplete(__FUNCTION__);
                    return true;
                }

            } else {

                $deleted = $this->ormService->db->delete($this->table_name, [
                    $this->primary_key => $pk_for_delete
                ]);

                if ($deleted) { // Ensure deleted from db
                    $this->onDeleted($resource);
                    $this->ormService->events->doEvent('orm.resource.deleted', $resource);
                    $this->doComplete(__FUNCTION__);
                    return true;
                }

            }

            $this->doComplete(__FUNCTION__);
            return false;

        } finally {
            $this->doReset(__FUNCTION__);
        }

    }

}