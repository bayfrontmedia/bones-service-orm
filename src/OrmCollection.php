<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

namespace Bayfront\BonesService\Orm;

use Bayfront\BonesService\Orm\Exceptions\DoesNotExistException;
use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\Interfaces\QueryParserInterface;
use Bayfront\BonesService\Orm\Models\ResourceModel;
use Bayfront\SimplePdo\Query;

/**
 * Collection of resources.
 */
class OrmCollection
{

    private ResourceModel $resourceModel;
    private Query $query;
    private QueryParserInterface $parser;
    /** @var array<array<mixed>> */
    private array $collection;
    private ?int $limit;
    /** @var array<string, mixed> */
    private array $cursors;
    private bool $has_more;

    /**
     * @param ResourceModel $resourceModel
     * @param Query $query
     * @param QueryParserInterface $parser
     * @param array<array<mixed>> $collection
     * @param string $cursor_field
     * @param int|null $limit
     * @param array<string, mixed> $cursors (Unmodified cursor field values as first/last keys. Defaults to the values in the collection)
     * @param bool $has_more (Whether more results exist in the direction of the cursor pagination)
     */
    public function __construct(ResourceModel $resourceModel, Query $query, QueryParserInterface $parser, array $collection, string $cursor_field, int|null $limit, array $cursors = [], bool $has_more = false)
    {
        $this->resourceModel = $resourceModel;
        $this->query = $query;
        $this->parser = $parser;
        $this->collection = $collection;
        $this->limit = $limit;
        $this->has_more = $has_more;

        if (empty($cursors) && !empty($collection)) {
            $cursors = [
                'first' => $collection[array_key_first($collection)][$cursor_field] ?? null,
                'last' => $collection[array_key_last($collection)][$cursor_field] ?? null
            ];
        }

        $this->cursors = $cursors;
    }

    /**
     * Get total aggregate count from query.
     *
     * This method queries the database.
     *
     * @return int
     */
    private function getAggregateCount(): int
    {
        $count = $this->query->aggregate($this->query::AGGREGATE_COUNT);
        return (int)$count;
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
            return $fx === $this->query::AGGREGATE_COUNT;
        }

        if (!in_array($col, $this->resourceModel->getAllowedFieldsRead(), true)) {
            return false;
        }

        return true;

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
     * @return array<array<mixed>>
     */
    public function list(): array
    {
        return $this->collection;
    }

    /**
     * Read single resource from the collection.
     *
     * @param mixed $primary_key_id
     * @return array<mixed>
     * @throws DoesNotExistException
     */
    public function read(mixed $primary_key_id): array
    {

        foreach ($this->collection as $resource) {

            if (isset($resource[$this->resourceModel->getPrimaryKey()]) && $resource[$this->resourceModel->getPrimaryKey()] === $primary_key_id) {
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
     * @return array<string, mixed>
     * @throws InvalidRequestException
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
                        'has_more' => $this->has_more
                    ],
                    'cursor' => [
                        'first' => null,
                        'last' => null
                    ]
                ];

                if ($results_current > 0) {

                    if (isset($this->cursors['first']) && is_scalar($this->cursors['first'])) {
                        $return['cursor']['first'] = base64_encode((string)$this->cursors['first']);
                    }

                    if (isset($this->cursors['last']) && is_scalar($this->cursors['last'])) {
                        $return['cursor']['last'] = base64_encode((string)$this->cursors['last']);
                    }

                }

            }

            return $return;

        }

    }

    /**
     * Get aggregate results from query.
     *
     * This method queries the database once for each aggregate function.
     *
     * @return array<string, array<string, float>>
     * @throws InvalidRequestException
     */
    public function getAggregate(): array
    {

        $return = [];

        foreach ($this->parser->getAggregate() as $clause) {

            if (!is_array($clause)) {
                throw new InvalidRequestException('Unable to get aggregate: Invalid aggregate clause');
            }

            foreach ($clause as $fx => $col) {

                $fx = strtoupper($fx);

                if (!in_array($fx, [
                    $this->query::AGGREGATE_AVG,
                    $this->query::AGGREGATE_AVG_DISTINCT,
                    $this->query::AGGREGATE_COUNT,
                    $this->query::AGGREGATE_COUNT_DISTINCT,
                    $this->query::AGGREGATE_MAX,
                    $this->query::AGGREGATE_MIN,
                    $this->query::AGGREGATE_SUM,
                    $this->query::AGGREGATE_SUM_DISTINCT
                ])) {
                    throw new InvalidRequestException('Unable to list resource: Invalid aggregate function (' . $fx . ')');
                }

                if (!is_string($col) || !$this->isValidAggregateColumn($fx, $col)) {
                    throw new InvalidRequestException('Unable to list resource: Invalid aggregate column');
                }

                $column = $col === '*' ? '*' : $this->resourceModel->getTableName() . '.' . $col; // Support joins
                $return[$col][$fx] = $this->query->aggregate($fx, $column);

            }

        }

        return $return;

    }

    /**
     * Get total number of database queries.
     *
     * This is the total recorded by the Db instance for all database connections,
     * not only the queries of this collection.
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
     * This is the total recorded by the Db instance for all database connections,
     * not only the queries of this collection.
     * It does not include time spent processing results (see getProcessingTime).
     *
     * @param int $decimals
     * @return float
     */
    public function getQueryTime(int $decimals = 3): float
    {
        return $this->resourceModel->ormService->db->getQueryTime($decimals);
    }

    /**
     * Get total time elapsed in seconds for ORM processing, excluding database queries.
     *
     * @param int $decimals
     * @return float
     */
    public function getProcessingTime(int $decimals = 3): float
    {
        return $this->resourceModel->ormService->getProcessingTime($decimals);
    }

}