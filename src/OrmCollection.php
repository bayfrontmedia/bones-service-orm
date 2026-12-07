<?php

namespace Bayfront\BonesService\Orm;

use Bayfront\BonesService\Orm\Exceptions\DoesNotExistException;
use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\Exceptions\UnexpectedException;
use Bayfront\BonesService\Orm\Interfaces\QueryParserInterface;
use Bayfront\BonesService\Orm\Models\ResourceModel;
use Bayfront\SimplePdo\Aggregate;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Query;

/**
 * Collection of resources.
 */
class OrmCollection
{

    private ResourceModel $resourceModel;
    private Query $query;
    private QueryParserInterface $parser;
    private array $collection;
    private ?int $limit;
    private ?string $first_cursor;
    private ?string $last_cursor;

    /**
     * @param ResourceModel $resourceModel
     * @param Query $query
     * @param QueryParserInterface $parser
     * @param array $collection
     * @param int|null $limit (null = no limit)
     * @param string|null $first_cursor (Cursor of the first resource in the collection)
     * @param string|null $last_cursor (Cursor of the last resource in the collection)
     */
    public function __construct(ResourceModel $resourceModel, Query $query, QueryParserInterface $parser, array $collection, int|null $limit, ?string $first_cursor = null, ?string $last_cursor = null)
    {
        $this->resourceModel = $resourceModel;
        $this->query = $query;
        $this->parser = $parser;
        $this->collection = $collection;
        $this->limit = $limit;
        $this->first_cursor = $first_cursor;
        $this->last_cursor = $last_cursor;
    }

    /**
     * Get total aggregate count from query.
     *
     * This method queries the database.
     *
     * @return int
     * @throws UnexpectedException
     */
    private function getAggregateCount(): int
    {

        if (!empty($this->parser->getGroup())) {

            /*
             * Aggregate functions are calculated per group when GROUP BY is used,
             * so count the number of groups using a subquery.
             */

            try {

                $sql = preg_replace('/ LIMIT -?\d+( OFFSET \d+)?$/', '', $this->query->toSql());

                return (int)$this->resourceModel->ormService->db->single('SELECT COUNT(*) FROM (' . $sql . ') AS orm_groups', $this->query->getParameters());

            } catch (QueryException $e) {
                throw new UnexpectedException('Unable to get pagination: Error counting results', 0, $e);
            }

        }

        try {
            return (int)$this->query->aggregate(Aggregate::COUNT);
        } catch (QueryException) {
            throw new UnexpectedException('Unable to get pagination: Error counting results');
        }

    }

    /**
     * Protect against SQL injection by validating aggregate column names.
     *
     * @param string $fx
     * @param string $col
     * @return bool
     */
    private function isValidAggregateColumn(string $fx, string $col): bool
    {

        if ($col === '*') {
            return $fx === Aggregate::COUNT->value;
        }

        if (!in_array($col, $this->resourceModel->getAllowedFieldsRead(), true)) {
            return false;
        }

        return true;

    }

    /**
     * Convert an aggregate result to a number.
     *
     * Numeric strings (such as SUM and AVG of DECIMAL and INT columns) are converted without rounding,
     * and null (no matching rows) is returned as 0.
     * Other values, such as MIN and MAX of text or date columns, are returned as provided by the database.
     *
     * @param mixed $value
     * @return mixed
     */
    private function toNumber(mixed $value): mixed
    {
        return match (true) {
            $value === null => 0,
            is_string($value) && is_numeric($value) => $value + 0,
            default => $value
        };
    }

    /**
     * Get model instance of collection.
     *
     * @return ResourceModel
     */
    public function getModel(): ResourceModel
    {
        return $this->resourceModel;
    }

    /**
     * Get fully namespaced class of collection.
     *
     * @return string
     */
    public function getModelClassName(): string
    {
        return $this->resourceModel::class;
    }

    /**
     * Get primary key field name of collection.
     *
     * @return string
     */
    public function getPrimaryKey(): string
    {
        return $this->resourceModel->getPrimaryKey();
    }

    /**
     * Get collection count.
     *
     * @return int
     */
    public function getCount(): int
    {
        return count($this->collection);
    }

    /**
     * List collection.
     *
     * @return array
     */
    public function list(): array
    {
        return $this->collection;
    }

    /**
     * Read single resource from the collection.
     *
     * @param mixed $primary_key_id
     * @return array
     * @throws DoesNotExistException
     */
    public function read(mixed $primary_key_id): array
    {

        foreach ($this->collection as $resource) {

            $value = $resource[$this->resourceModel->getPrimaryKey()] ?? null;

            if (is_scalar($value) && is_scalar($primary_key_id) && (string)$value === (string)$primary_key_id) {
                return $resource;
            }

        }

        throw new DoesNotExistException('Unable to read resource from collection: Resource does not exist');

    }

    /**
     * Get collection pagination.
     *
     * This method queries the database.
     *
     * @return array
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    public function getPagination(): array
    {

        $pagination = strtolower($this->parser->getPagination());

        if ($pagination == '') {

            return [];

        } else {

            if (!in_array($pagination, [
                $this->parser::PAGINATION_PAGE,
                $this->parser::PAGINATION_CURSOR
            ])) {
                throw new InvalidRequestException('Unable to get pagination: Invalid pagination value (' . strtolower($pagination) . ')');
            }

            $results_current = $this->getCount();

            if ($pagination == $this->parser::PAGINATION_PAGE) {

                $results_total = $this->getAggregateCount();
                $page_current = $this->parser->getPage();

                if (is_int($this->limit) && $this->limit > 0) {
                    $page_total = ceil($results_total / $this->limit);
                } else { // Limit = NULL (no limit) or 0
                    $page_total = 1;
                }

                $return = [
                    'results' => [
                        'current' => $results_current,
                        'total' => $results_total,
                        'from' => null,
                        'to' => null
                    ],
                    'page' => [
                        'size' => ($this->limit !== null) ? $this->limit : $results_current,
                        'current' => $page_current,
                        'previous' => null,
                        'next' => null,
                        'total' => $page_total
                    ]
                ];

                if ($results_current > 0) {

                    if (is_int($this->limit) && $this->limit > 0) {
                        $return['results']['to'] = $this->limit * $page_current;
                    } else {
                        $return['results']['to'] = $results_total;
                    }

                    if ($results_total < $return['results']['to']) { // Last page
                        $return['results']['to'] = $results_total;
                    }

                    $return['results']['from'] = $return['results']['to'] - $results_current + 1;

                    if ($page_current > 1) {
                        $return['page']['previous'] = $page_current - 1;
                    }

                    if ($page_total > $page_current) {
                        $return['page']['next'] = $page_current + 1;
                    }

                } else if ($page_total > 0 && $page_current == 2) {
                    $return['page']['previous'] = 1;
                }

            } else { // $this->parser::PAGINATION_CURSOR

                $return = [
                    'results' => [
                        'current' => $results_current,
                    ],
                    'cursor' => [
                        'first' => $this->first_cursor,
                        'last' => $this->last_cursor
                    ]
                ];

            }

            return $return;

        }

    }

    /**
     * Get aggregate results from query.
     *
     * This method queries the database once for each aggregate function,
     * up to the model's maximum number of aggregates.
     *
     * Numeric results are returned as numbers (without rounding), and results with no matching rows as 0.
     * Other results, such as MIN and MAX of text or date columns, are returned as provided by the database.
     *
     * Aggregate functions cannot be used with group, as they would be calculated per group.
     * An InvalidRequestException is thrown if both are requested.
     *
     * @return array
     * @throws InvalidRequestException
     * @throws UnexpectedException
     */
    public function getAggregate(): array
    {

        $return = [];
        $total = 0;

        if (!empty($this->parser->getAggregate()) && !empty($this->parser->getGroup())) {
            throw new InvalidRequestException('Unable to get aggregate: Aggregate functions cannot be used with group');
        }

        foreach ($this->parser->getAggregate() as $clause) {

            if (!is_array($clause)) {
                throw new InvalidRequestException('Unable to get aggregate: Invalid aggregate clause');
            }

            foreach ($clause as $fx => $col) {

                $total++;

                if ($total > $this->resourceModel->getMaxAggregates()) {
                    throw new InvalidRequestException('Unable to get aggregate: Request exceeds maximum number of aggregates (' . $this->resourceModel->getMaxAggregates() . ')');
                }

                $fx = strtoupper((string)$fx);
                $aggregate = Aggregate::tryFrom($fx);

                if ($aggregate === null) {
                    throw new InvalidRequestException('Unable to list resource: Invalid aggregate function (' . $fx . ')');
                }

                if (!is_string($col) || !$this->isValidAggregateColumn($fx, $col)) {
                    throw new InvalidRequestException('Unable to list resource: Invalid aggregate column');
                }

                $column = $col === '*' ? '*' : $this->resourceModel->getTableName() . '.' . $col; // Support joins

                try {
                    $return[$col][$fx] = $this->toNumber($this->query->aggregate($aggregate, $column));
                } catch (QueryException) {
                    throw new UnexpectedException('Unable to get aggregate: Error building query');
                }

            }

        }

        return $return;

    }

    /**
     * Get total number of database queries.
     *
     * @return int
     */
    public function getTotalQueries(): int
    {
        return $this->resourceModel->ormService->db->getTotalQueries();
    }

    /**
     * Get total time elapsed in seconds for all database queries.
     *
     * @param int $decimals
     * @return float
     */
    public function getQueryTime(int $decimals = 3): float
    {
        return $this->resourceModel->ormService->db->getQueryTime($decimals);
    }

}