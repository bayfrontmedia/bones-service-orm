<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

namespace Bayfront\BonesService\Orm\Interfaces;

interface QueryParserInterface
{

    /*
     * Valid pagination methods
     */
    public const PAGINATION_PAGE = 'page';
    public const PAGINATION_CURSOR = 'cursor';
    public const PAGINATION_BEFORE = 'before';
    public const PAGINATION_AFTER = 'after';

    /**
     * Get fields to be returned in dot notation.
     *
     * See: https://github.com/bayfrontmedia/simple-pdo/blob/master/docs/query-builder.md#select
     *
     * @return array<mixed>
     */
    public function getFields(): array;

    /**
     * Get fields to filter by.
     *
     * See: https://github.com/bayfrontmedia/simple-pdo/blob/master/docs/query-builder.md#where
     *
     * @return array<mixed>
     */
    public function getFilter(): array;

    /**
     * Get case-insensitive search string.
     *
     * @return string
     */
    public function getSearch(): string;

    /**
     * Get fields to sort/order by.
     *
     * See: https://github.com/bayfrontmedia/simple-pdo/blob/master/docs/query-builder.md#orderby
     *
     * Values without a prefix or prefixed with a + will be ordered ascending.
     * Values prefixed with a - will be ordered descending.
     *
     * @return array<mixed>
     */
    public function getSort(): array;

    /**
     * Get fields to group by.
     *
     * See: https://github.com/bayfrontmedia/simple-pdo/blob/master/docs/query-builder.md#groupby
     *
     * @return array<mixed>
     */
    public function getGroup(): array;

    /**
     * Get limit.
     *
     * See: https://github.com/bayfrontmedia/simple-pdo/blob/master/docs/query-builder.md#limit
     *
     * @return null|int (-1 for maximum allowed)
     */
    public function getLimit(): ?int;

    /**
     * Get pagination method.
     *
     * @return string
     */
    public function getPaginationMethod(): string;

    /**
     * Get page.
     *
     * @return int
     */
    public function getPage(): int;

    /**
     * Get before cursor.
     *
     * @return string
     */
    public function getBeforeCursor(): string;

    /**
     * Get after cursor.
     *
     * @return string
     */
    public function getAfterCursor(): string;

    /**
     * Get aggregate functions.
     *
     * See: https://github.com/bayfrontmedia/simple-pdo/blob/master/docs/query-builder.md#aggregate
     *
     * @return array<mixed>
     */
    public function getAggregate(): array;

    /**
     * Get pagination.
     *
     * @return string
     */
    public function getPagination(): string;

}