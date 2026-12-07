<?php

namespace Bayfront\BonesService\Orm\Utilities;

use Bayfront\ArrayHelpers\Arr;
use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\Exceptions\UnexpectedException;
use Bayfront\BonesService\Orm\Interfaces\QueryParserInterface;
use Bayfront\BonesService\Orm\Models\ResourceModel;
use Bayfront\SimplePdo\Condition;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Identifier;
use Bayfront\SimplePdo\Operator;
use Bayfront\SimplePdo\Query;
use Bayfront\StringHelpers\Str;

/**
 * Builds the database query used by the ResourceModel list() method.
 *
 * A new instance is used for each query, so joins and other query state
 * are never shared between queries.
 */
class ListQuery
{

    private ResourceModel $model;
    private Query $query;
    private QueryParserInterface $parser;

    /**
     * @param ResourceModel $model
     * @param Query $query (Query with the model's table already defined)
     * @param QueryParserInterface $parser
     */
    public function __construct(ResourceModel $model, Query $query, QueryParserInterface $parser)
    {
        $this->model = $model;
        $this->query = $query;
        $this->parser = $parser;
    }

    /**
     * Joined related tables.
     * Key = relationship path ("parent_table_or_alias.column"), value = alias
     *
     * The same relationship path always resolves to the same alias,
     * so a related table is only joined once for each path.
     *
     * @var array
     */
    private array $joins = [];

    /**
     * Aliases of selected related fields.
     * Key = alias, value = field path in dot notation (e.g. "owner.name")
     *
     * @var array
     */
    private array $related_aliases = [];

    /**
     * Selected columns, used to prevent the same column from being selected more than once.
     * Key = "table_or_alias.field", value = true
     *
     * @var array
     */
    private array $selected = [];

    /**
     * Defined limit (null = no limit).
     *
     * @var int|null
     */
    private ?int $limit = null;

    /**
     * Results are queried in reverse order, and must be reversed after querying.
     *
     * @var bool
     */
    private bool $is_reversed = false;

    /**
     * Build the list query.
     *
     * @param bool $list_all (Override any limits to list all existing)
     * @return Query
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    public function build(bool $list_all = false): Query
    {

        $this->selectFields($this->model, $this->getListFields());
        $this->filter();
        $this->search();
        $this->sort();
        $this->group();

        if ($list_all === false) {
            $this->limit();
        }

        $this->paginate();

        return $this->query;

    }

    /**
     * Get defined limit.
     *
     * @return int|null (null = no limit)
     */
    public function getLimit(): ?int
    {
        return $this->limit;
    }

    /**
     * Are results queried in reverse order?
     * If so, they must be reversed after querying.
     *
     * @return bool
     */
    public function isReversed(): bool
    {
        return $this->is_reversed;
    }

    /**
     * Format a queried result by nesting selected related fields
     * (e.g. "owner.name" becomes ['owner' => ['name' => ...]]).
     *
     * @param array $result
     * @return array
     */
    public function formatResult(array $result): array
    {

        foreach ($this->related_aliases as $alias => $path) {

            if (array_key_exists($alias, $result)) {
                Arr::set($result, $path, $result[$alias]);
                unset($result[$alias]);
            }

        }

        return $result;

    }

    /*
     * |--------------------------------------------------------------------------
     * | Fields
     * |--------------------------------------------------------------------------
     */

    /**
     * Get fields to select, ensuring the cursor field is always added.
     * If no fields are specified, all readable fields will be returned.
     *
     * @return array
     */
    private function getListFields(): array
    {

        $fields = $this->parser->getFields();

        if (empty($fields)) {
            return $this->model->getAllowedFieldsRead();
        }

        foreach ($fields as $field) {
            if ($field == $this->model->getCursorField() || str_starts_with($field, '*')) {
                return $fields;
            }
        }

        return array_merge($fields, [$this->model->getCursorField()]);

    }

    /**
     * Add field(s) to the query.
     *
     * @param ResourceModel $model
     * @param array $fields
     * @param string $path (Path to the related model in dot notation, or empty for this model)
     * @param string|null $alias (Alias of the joined related table, or null for this model)
     * @return void
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function selectFields(ResourceModel $model, array $fields, string $path = '', ?string $alias = null): void
    {

        foreach ($fields as $field) {

            if (str_contains($field, '.')) { // Related

                if (count(explode('.', $field)) > $this->model->getMaxRelatedDepth()) {
                    throw new InvalidRequestException('Unable to list resource: Request exceeds maximum related field depth (' . $this->model->getMaxRelatedDepth() . ')');
                }

                $field_exp = explode('.', $field, 2);

                if ($field_exp[0] == '*') { // *.x

                    foreach ($model->getAllowedFieldsRead() as $allowed) {

                        if (str_starts_with($field_exp[1], '*') && isset($model->getRelatedFields()[$allowed])) {
                            $this->selectRelatedFields($model, $allowed, $field_exp[1], $path, $alias);
                        } else {
                            $this->selectField($model, $allowed, $path, $alias);
                        }

                    }

                } else if (isset($model->getRelatedFields()[$field_exp[0]]) && in_array($field_exp[0], $model->getAllowedFieldsRead())) {

                    $this->selectRelatedFields($model, $field_exp[0], $field_exp[1], $path, $alias);

                } else {
                    throw new InvalidRequestException('Unable to list resource: Invalid related field (' . ltrim($path . '.' . $field, '.') . ')');
                }

            } else if ($field == '*') {

                foreach ($model->getAllowedFieldsRead() as $allowed) {
                    $this->selectField($model, $allowed, $path, $alias);
                }

            } else {

                $this->selectField($model, $field, $path, $alias);

            }

        }

    }

    /**
     * Join a related model and add its field(s) to the query.
     *
     * @param ResourceModel $model (Parent model)
     * @param string $column (Related field of the parent model)
     * @param string $field (Field(s) to select from the related model)
     * @param string $path
     * @param string|null $alias (Alias of the parent model's table, or null for this model)
     * @return void
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function selectRelatedFields(ResourceModel $model, string $column, string $field, string $path, ?string $alias): void
    {
        $rel_alias = $this->getJoinAlias($model, $alias ?? $model->getTableName(), $column);
        $this->selectFields($model->getRelatedModel($column), [$field], ltrim($path . '.' . $column, '.'), $rel_alias);
    }

    /**
     * Add a single field to the query.
     *
     * Fields of related models are selected using an alias, and nested using formatResult().
     *
     * @param ResourceModel $model
     * @param string $field (Field name, or JSON field as COLUMN->KEY)
     * @param string $path
     * @param string|null $alias
     * @return void
     * @throws InvalidRequestException
     */
    private function selectField(ResourceModel $model, string $field, string $path, ?string $alias): void
    {

        $column = explode('->', $field, 2)[0];

        if (!in_array($column, $model->getAllowedFieldsRead())) {
            throw new InvalidRequestException('Unable to list resource: Invalid field (' . ltrim($path . '.' . $column, '.') . ')');
        }

        $select_key = ($alias ?? $model->getTableName()) . '.' . $field;

        if (isset($this->selected[$select_key])) {
            return;
        }

        $this->selected[$select_key] = true;

        try {

            if ($alias === null) { // This model

                $this->query->select($field);

            } else { // Related model

                $select_alias = '_orm_' . (count($this->related_aliases) + 1);

                $this->query->select($alias . '.' . $field . ' AS ' . $select_alias);

                $this->related_aliases[$select_alias] = $path . '.' . str_replace('->', '.', $field);

            }

        } catch (QueryException) { // Invalid JSON key
            throw new InvalidRequestException('Unable to list resource: Invalid field (' . ltrim($path . '.' . $field, '.') . ')');
        }

    }

    /*
     * |--------------------------------------------------------------------------
     * | Joins
     * |--------------------------------------------------------------------------
     */

    /**
     * Get the alias of a joined related table, joining the table if needed.
     *
     * Related resources outside the related model's scope, or which are soft-deleted,
     * are excluded in the join condition, so the parent resource is still returned,
     * and the related fields are null.
     *
     * @param ResourceModel $model (Parent model)
     * @param string $parent_ref (Table name or alias of the parent model)
     * @param string $column (Related field of the parent model)
     * @return string
     * @throws UnexpectedException
     */
    private function getJoinAlias(ResourceModel $model, string $parent_ref, string $column): string
    {

        $join_key = $parent_ref . '.' . $column;

        if (isset($this->joins[$join_key])) {
            return $this->joins[$join_key];
        }

        $rel_model = $model->getRelatedModel($column);

        // Alias as table name initials + join number

        preg_match_all('/(?:^|_)([a-zA-Z])/', $rel_model->getTableName(), $matches);
        $rel_alias = implode('', $matches[1]) . (count($this->joins) + 1);

        try {
            $this->query->leftJoin($rel_model->getTableName() . ' AS ' . $rel_alias, $join_key, $rel_alias . '.' . $rel_model->getPrimaryKey(), $rel_model->getJoinConditions($rel_alias));
        } catch (QueryException) {
            throw new UnexpectedException('Unable to list resource: Error joining related field (' . $column . ')');
        }

        $this->joins[$join_key] = $rel_alias;

        return $rel_alias;

    }

    /**
     * Resolve a field in dot notation (e.g. "owner.tenant.name") to a column reference,
     * joining any related tables as needed.
     *
     * @param string $field
     * @param string $type (Used for exception messages, e.g. filter or sort)
     * @return array (Column reference as "table_or_alias.column", model which owns the column, column name)
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function resolveField(string $field, string $type): array
    {

        $parts = explode('.', $field);

        if (count($parts) > $this->model->getMaxRelatedDepth()) {
            throw new InvalidRequestException('Unable to list resource: Request exceeds maximum related ' . $type . ' depth (' . $this->model->getMaxRelatedDepth() . ')');
        }

        $column = array_pop($parts);

        $model = $this->model;
        $ref = $this->model->getTableName();

        foreach ($parts as $related_field) {

            if (!isset($model->getRelatedFields()[$related_field]) || !in_array($related_field, $model->getAllowedFieldsRead())) {
                throw new InvalidRequestException('Unable to list resource: Invalid ' . $type . ' field (' . $field . ')');
            }

            $ref = $this->getJoinAlias($model, $ref, $related_field);
            $model = $model->getRelatedModel($related_field);

        }

        if (!in_array($column, $model->getAllowedFieldsRead())) {
            throw new InvalidRequestException('Unable to list resource: Invalid ' . $type . ' field (' . $field . ')');
        }

        return [$ref . '.' . $column, $model, $column];

    }

    /*
     * |--------------------------------------------------------------------------
     * | Filter
     * |--------------------------------------------------------------------------
     */

    /**
     * Iterate fields to apply the query filter to all values (supports dynamic variables).
     *
     * The fields cannot be converted to dot notation, since a field may have a dot in the name
     * when referencing a related field.
     *
     * @param array $fields
     * @return array
     */
    private function applyQueryFilter(array $fields): array
    {

        foreach ($fields as $key => $value) {

            if (is_array($value)) {
                $fields[$key] = $this->applyQueryFilter($value);
            } else {
                $fields[$key] = $this->model->ormService->filters->doFilter('orm.query.filter', $value);
            }

        }

        return $fields;

    }

    /**
     * Add filters to the query.
     *
     * All filters are placed inside a group, so they cannot affect other conditions
     * of the query (soft-deletes, search and conditions added by onReading).
     *
     * @return void
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function filter(): void
    {

        $filters = $this->applyQueryFilter($this->parser->getFilter());

        if (empty(array_filter($filters))) {
            return;
        }

        try {

            $this->query->startGroup(Condition::AND);

            $this->filterFields($filters, Condition::AND);

            $this->query->endGroup();

        } catch (QueryException) {
            throw new UnexpectedException('Unable to list resource: Error applying filter');
        }

    }

    /**
     * Get condition (AND/OR) from filter key (_and/_or), or null if the key is not a condition.
     *
     * @param string $key
     * @return Condition|null
     */
    private function getCondition(string $key): ?Condition
    {

        if (!str_starts_with($key, '_')) { // Field names are not conditions
            return null;
        }

        return Condition::tryFrom(strtoupper(substr($key, 1)));

    }

    /**
     * Add filter fields to the query.
     *
     * Each filter is an array containing COLUMN => [OPERATOR => VALUE] rules,
     * and/or groups keyed as _and/_or containing an array of filters.
     *
     * A group opens parentheses, joined to the previous condition by the group's condition.
     * The first group found directly inside a newly opened group is not nested again.
     * Instead, its rules are added to the open group, joined by its condition.
     * (See the QueryParserInterface getFilter documentation for examples.)
     *
     * @param array $filters
     * @param Condition $condition (Condition used to join rules: AND/OR)
     * @param bool $group_opened (Has a group just been opened?)
     * @return void
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function filterFields(array $filters, Condition $condition, bool $group_opened = false): void
    {

        foreach ($filters as $filter) {

            if (!is_array($filter)) {
                throw new InvalidRequestException('Unable to list resource: Invalid filter format');
            }

            foreach ($filter as $field => $rules) {

                $field = (string)$field;
                $group_condition = $this->getCondition($field);

                if ($group_condition === null) { // Rule

                    $group_opened = false;

                    $this->addFilterRules($field, $rules, $condition);

                } else if ($group_opened === true) { // Rules of the open group

                    $group_opened = false;

                    if (!is_array($rules)) {
                        throw new InvalidRequestException('Unable to list resource: Invalid filter condition definition for field (' . $field . ')');
                    }

                    foreach ($rules as $definitions) {

                        if (!is_array($definitions)) {
                            throw new InvalidRequestException('Unable to list resource: Invalid filter condition value for field (' . $field . ')');
                        }

                        foreach ($definitions as $column => $definition) {
                            $this->addFilterRules((string)$column, $definition, $group_condition);
                        }

                    }

                } else { // Start group

                    if (!is_array($rules)) {
                        throw new InvalidRequestException('Unable to list resource: Invalid filter condition definition for field (' . $field . ')');
                    }

                    try {

                        $this->query->startGroup($group_condition);

                        $this->filterFields($rules, $group_condition, true);

                        $this->query->endGroup();

                        $group_opened = false;

                    } catch (QueryException) {
                        throw new InvalidRequestException('Unable to list resource: Invalid filter group condition');
                    }

                }

            }

        }

    }

    /**
     * Add rules for a single filter field to the query.
     *
     * @param string $field
     * @param mixed $rules (Array as OPERATOR => VALUE)
     * @param Condition $condition (AND/OR)
     * @return void
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function addFilterRules(string $field, mixed $rules, Condition $condition): void
    {

        if (!is_array($rules)) {
            throw new InvalidRequestException('Unable to list resource: Invalid filter value for field (' . $field . ')');
        }

        [$column_ref, $model, $column] = $this->resolveField($field, 'filter');

        foreach ($rules as $operator => $value) {

            $operator = (string)$operator;

            // Convert UUID to binary for binary fields

            if (in_array($column, $model->getBinaryFields())) {
                $value = $this->uuidToBinaryValue($operator, $value);
            }

            try {

                if ($condition === Condition::OR) {
                    $this->query->orWhere($column_ref, $operator, $value);
                } else {
                    $this->query->where($column_ref, $operator, $value);
                }

            } catch (QueryException) {
                throw new InvalidRequestException('Unable to list resource: Invalid filter definition for field (' . $field . ')');
            }

        }

    }

    /**
     * Convert filter value(s) from UUID to binary.
     *
     * @param string $operator
     * @param mixed $value
     * @return mixed
     */
    private function uuidToBinaryValue(string $operator, mixed $value): mixed
    {

        $resolved = Operator::tryFrom($operator);

        if ($resolved === Operator::NULL || $resolved === Operator::NOT_NULL) {
            return $value;
        }

        if (($resolved === Operator::IN || $resolved === Operator::NOT_IN) && is_string($value)) {
            $value = explode(',', $value); // Binary values may contain commas, so pass as an array
        }

        if (is_array($value)) {
            return array_map(fn($v) => is_string($v) ? Str::uuidToBin($v) : $v, $value);
        }

        if (is_string($value)) {
            return Str::uuidToBin($value);
        }

        return $value;

    }

    /*
     * |--------------------------------------------------------------------------
     * | Search, sort and group
     * |--------------------------------------------------------------------------
     */

    /**
     * Add case-insensitive search to the query.
     *
     * Only the model's search fields are searched.
     * Binary UUID fields are skipped as they cannot be searched using LIKE.
     *
     * @return void
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function search(): void
    {

        $search = $this->parser->getSearch();

        if ($search === '') {
            return;
        }

        $search_fields = array_diff($this->model->getSearchFields(), $this->model->getBinaryFields());

        if (empty($search_fields)) {
            throw new InvalidRequestException('Unable to list resource: Search is not supported for this resource');
        }

        try {

            $this->query->startGroup(Condition::AND);

            foreach ($search_fields as $field) {

                /*
                 * LOWER() allows case-insensitive search of fields
                 * which use a binary collation, such as JSON fields.
                 */

                $this->query->orWhere(Query::raw('LOWER(' . Identifier::quote($this->model->getTableName() . '.' . $field) . ')'), Operator::HAS_INSENSITIVE, mb_strtolower($search));

            }

            $this->query->endGroup();

        } catch (QueryException) {
            throw new UnexpectedException('Unable to list resource: Error performing search');
        }

    }

    /**
     * Add sort/ORDER BY to the query.
     *
     * When no sort is specified, results are sorted by:
     *
     * - The cursor field when using cursor-based pagination
     * - The primary key otherwise
     *
     * @return void
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function sort(): void
    {

        $fields = array_filter($this->parser->getSort(), fn($field) => trim($field) !== '');

        if (empty($fields)) {

            if ($this->parser->getPaginationMethod() == $this->parser::PAGINATION_BEFORE) {

                /*
                 * Sort descending to get the results nearest the cursor.
                 * The results are reversed after querying.
                 */

                $this->is_reversed = true;
                $fields = ['-' . $this->model->getCursorField()];

            } else if ($this->parser->getPaginationMethod() == $this->parser::PAGINATION_AFTER) {
                $fields = [$this->model->getCursorField()];
            } else {
                $fields = [$this->model->getPrimaryKey()];
            }

        }

        $resolved_fields = [];

        foreach ($fields as $field) {

            /*
             * The + character may have been interpreted as a space if the URL
             * was not encoded. Therefore, spaces must be trimmed from this string.
             */

            $field = ltrim($field, ' ');
            $prefix = '';

            if (str_starts_with($field, '-') || str_starts_with($field, '+')) {
                $prefix = $field[0];
                $field = substr($field, 1);
            }

            [$column_ref] = $this->resolveField($field, 'sort');

            $resolved_fields[] = $prefix . $column_ref;

        }

        try {
            $this->query->orderBy($resolved_fields);
        } catch (QueryException) {
            throw new UnexpectedException('Unable to list resource: Error applying sort');
        }

    }

    /**
     * Add GROUP BY to the query.
     *
     * @return void
     * @throws InvalidRequestException
     */
    private function group(): void
    {

        $fields = $this->parser->getGroup();

        if (empty($fields)) {
            return;
        }

        $resolved_fields = [];

        foreach ($fields as $field) {

            if (!in_array($field, $this->model->getAllowedFieldsRead())) {
                throw new InvalidRequestException('Unable to list resource: Invalid group field (' . $field . ')');
            }

            $resolved_fields[] = $this->model->getTableName() . '.' . $field;

        }

        try {
            $this->query->groupBy($resolved_fields);
        } catch (QueryException) {
            throw new InvalidRequestException('Unable to list resource: Invalid group field');
        }

    }

    /*
     * |--------------------------------------------------------------------------
     * | Limit and pagination
     * |--------------------------------------------------------------------------
     */

    /**
     * Add LIMIT to the query.
     *
     * @return void
     * @throws InvalidRequestException
     */
    private function limit(): void
    {

        $limit = $this->parser->getLimit();
        $max_limit = $this->model->getMaxLimit();

        if ($limit === null) {

            $this->limit = $this->model->getDefaultLimit();

        } else if ($limit == -1) {

            /*
             * If $max_limit = -1,
             * there is no limit to apply to the query (fetch all)
             */

            if ($max_limit > -1) {
                $this->limit = $max_limit;
            }

        } else if ($max_limit == -1 || $max_limit >= $limit) {

            $this->limit = $limit;

        } else {
            throw new InvalidRequestException('Unable to list resource: Limit (' . $limit . ') exceeds maximum limit (' . $max_limit . ')');
        }

        if ($this->limit !== null) {

            try {
                $this->query->limit($this->limit);
            } catch (QueryException $e) {
                throw new InvalidRequestException('Unable to list resource: Limit (' . $this->limit . ') cannot be less than zero', 0, $e);
            }

        }

    }

    /**
     * Add pagination to the query.
     *
     * Cursor values are base64-encoded values of the cursor field, exactly as stored in the database.
     *
     * @return void
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    private function paginate(): void
    {

        $method = $this->parser->getPaginationMethod();

        if ($method == $this->parser::PAGINATION_PAGE) {

            if (is_int($this->limit)) { // Limit must be defined for offset

                $offset = $this->limit * ($this->parser->getPage() - 1);

                try {
                    $this->query->offset($offset);
                } catch (QueryException $e) {
                    throw new InvalidRequestException('Unable to list resource: Offset (' . $offset . ') cannot be less than zero', 0, $e);
                }

            }

            return;

        }

        if ($method == $this->parser::PAGINATION_BEFORE) {
            $cursor = $this->parser->getBeforeCursor();
            $operator = Operator::LESS_THAN;
        } else if ($method == $this->parser::PAGINATION_AFTER) {
            $cursor = $this->parser->getAfterCursor();
            $operator = Operator::GREATER_THAN;
        } else {
            return;
        }

        $value = base64_decode($cursor, true);

        if ($value === false) {
            throw new InvalidRequestException('Unable to list resource: Invalid ' . $method . ' cursor value');
        }

        try {
            $this->query->where($this->model->getTableName() . '.' . $this->model->getCursorField(), $operator, $value);
        } catch (QueryException) {
            throw new UnexpectedException('Unable to list resource: Error applying ' . $method . ' cursor');
        }

    }

}
