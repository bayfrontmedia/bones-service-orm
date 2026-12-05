<?php

namespace Bayfront\BonesService\Orm\Traits;

use Bayfront\BonesService\Orm\Exceptions\UnexpectedException;
use Bayfront\BonesService\Orm\Models\ResourceModel;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Identifier;
use Bayfront\SimplePdo\Query;

/**
 * Prune resources.
 */
trait Prunable
{

    /**
     * Number of resources to query at a time when pruning.
     */
    private const int PRUNE_CHUNK_SIZE = 500;

    /**
     * Datetime field used to prune resources.
     *
     * @return string
     */
    abstract protected function getPruneField(): string;

    /**
     * Delete resources older than timestamp.
     *
     * Resources are queried in chunks, and deleting actions and events are executed for each deleted resource.
     *
     * NOTE: Since this method utilizes the model's delete() method, models with SoftDeletes trait
     * will be soft-deleted. Resources which are already soft-deleted are ignored.
     *
     * @param int $timestamp
     * @return void
     * @throws UnexpectedException
     */
    public function prune(int $timestamp): void
    {

        if (!$this instanceof ResourceModel) {
            throw new UnexpectedException('Unable to prune resource: Model must be instance of ResourceModel');
        }

        $datetime = date('Y-m-d H:i:s', $timestamp);
        $last_id = null;

        do {

            try {

                $query = $this->newQuery()->table($this->table_name)
                    ->select($this->primary_key)
                    ->where($this->getPruneField(), Query::OPERATOR_LESS_THAN, $datetime)
                    ->orderBy([$this->primary_key])
                    ->limit(self::PRUNE_CHUNK_SIZE);

                if ($last_id !== null) {
                    $query->where($this->primary_key, Query::OPERATOR_GREATER_THAN, $last_id);
                }

                $this->applyReadScope($query);

                $results = $this->ormService->timeQuery(fn() => $query->get());

            } catch (QueryException) {
                throw new UnexpectedException('Unable to prune resource: Error building query');
            }

            foreach ($results as $result) {
                $last_id = $result[$this->primary_key];
                $this->delete($this->binaryToUuidFields($result)[$this->primary_key]);
            }

        } while (count($results) == self::PRUNE_CHUNK_SIZE);

    }

    /**
     * Quietly hard-delete resources older than timestamp.
     *
     * All deletes are performed in the same database query, so the orm.resource.deleted event is not executed.
     *
     * @param int $timestamp
     * @return void
     * @throws UnexpectedException
     */
    public function pruneQuietly(int $timestamp): void
    {

        if (!$this instanceof ResourceModel) {
            throw new UnexpectedException('Unable to prune resource: Model must be instance of ResourceModel');
        }

        try {

            $this->ormService->db->query('DELETE FROM ' . Identifier::quote($this->table_name) . ' WHERE ' . Identifier::quote($this->getPruneField()) . ' < :date', [
                'date' => date('Y-m-d H:i:s', $timestamp)
            ]);

        } catch (QueryException) {
            throw new UnexpectedException('Unable to prune resource: Error building query');
        }

    }

}
