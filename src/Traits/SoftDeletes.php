<?php

namespace Bayfront\BonesService\Orm\Traits;

use Bayfront\BonesService\Orm\Exceptions\DoesNotExistException;
use Bayfront\BonesService\Orm\Exceptions\UnexpectedException;
use Bayfront\BonesService\Orm\Models\ResourceModel;
use Bayfront\BonesService\Orm\OrmResource;
use Bayfront\SimplePdo\Exceptions\QueryException;
use Bayfront\SimplePdo\Identifier;
use Bayfront\SimplePdo\Query;

/**
 * Soft-deletable resources.
 *
 * This trait overrides the read scope and delete methods of the ResourceModel.
 */
trait SoftDeletes
{

    /**
     * Number of resources to query at a time when purging trashed resources.
     */
    private const int PURGE_CHUNK_SIZE = 500;

    /**
     * Datetime field used to save the deleted at date.
     *
     * @return string
     */
    abstract protected function getDeletedAtField(): string;

    protected bool $with_trashed = false;
    protected bool $only_trashed = false;

    /**
     * Get the field used to save the soft-deleted date.
     *
     * @return string|null
     */
    public function getSoftDeleteField(): ?string
    {
        return $this->getDeletedAtField();
    }

    /**
     * Exclude soft-deleted resources from a query, unless the
     * withTrashed or onlyTrashed methods are used.
     *
     * @param Query $query
     * @return void
     * @throws QueryException
     */
    protected function applyReadScope(Query $query): void
    {

        if ($this->only_trashed === true) {
            $query->where($this->getDeletedAtField(), Query::OPERATOR_NOT_NULL, true);
        } else if ($this->with_trashed === false) {
            $query->where($this->getDeletedAtField(), Query::OPERATOR_NULL, true);
        }

    }

    /**
     * Reset trashed filters to default values.
     *
     * @return void
     */
    protected function resetReadScope(): void
    {
        $this->with_trashed = false;
        $this->only_trashed = false;
    }

    /**
     * Soft-delete resource, and execute the trashed actions and events.
     *
     * Must bypass the field validations used in the update() method.
     *
     * @param OrmResource $resource
     * @return bool
     * @throws UnexpectedException
     */
    protected function performDelete(OrmResource $resource): bool
    {

        try {

            $trashed = $this->ormService->db->update($this->table_name, [
                $this->getDeletedAtField() => date('Y-m-d H:i:s')
            ], [
                $this->primary_key => $this->primaryKeyToBinary($resource->getPrimaryKey())
            ]);

        } catch (QueryException) {
            throw new UnexpectedException('Unable to delete resource: Error building query');
        }

        if ($trashed) {
            $this->onTrashed($resource);
            $this->ormService->events->doEvent('orm.resource.trashed', $resource);
        }

        return $trashed;

    }

    /**
     * Filter the next query to include soft-deleted resources.
     *
     * NOTE: This method has no effect on methods within another trait.
     *
     * @return static
     * @throws UnexpectedException
     */
    public function withTrashed(): static
    {

        if (!$this instanceof ResourceModel) {
            throw new UnexpectedException('Unable to query resource: Model must be instance of ResourceModel');
        }

        $this->with_trashed = true;
        return $this;
    }

    /**
     * Filter the next query to include only soft-deleted resources.
     *
     * NOTE: This method has no effect on methods within another trait.
     *
     * @return static
     * @throws UnexpectedException
     */
    public function onlyTrashed(): static
    {

        if (!$this instanceof ResourceModel) {
            throw new UnexpectedException('Unable to query resource: Model must be instance of ResourceModel');
        }

        $this->only_trashed = true;
        return $this;
    }

    /**
     * Restore soft-deleted resource.
     *
     * If successful, the orm.resource.restored event is executed.
     *
     * @param mixed $primary_key_id
     * @return OrmResource
     * @throws DoesNotExistException
     * @throws UnexpectedException
     */
    public function restore(mixed $primary_key_id): OrmResource
    {

        if (!$this instanceof ResourceModel) {
            throw new UnexpectedException('Unable to restore resource: Model must be instance of ResourceModel');
        }

        return $this->runAction(__FUNCTION__, function () use ($primary_key_id): OrmResource {

            /*
             * Include soft-deleted resources in the next query.
             * This gets reset once the action ends.
             */

            $this->with_trashed = true;

            $previous = $this->find($primary_key_id);

            $this->onRestoring($previous);

            /*
             * Must bypass the field validations used in the update() method
             * in order to modify the deleted at field.
             */

            try {

                $restored = $this->ormService->db->update($this->table_name, [
                    $this->getDeletedAtField() => null
                ], [
                    $this->primary_key => $this->primaryKeyToBinary($primary_key_id)
                ]);

            } catch (QueryException) {
                throw new UnexpectedException('Unable to restore resource: Error building query');
            }

            if (!$restored) {
                throw new UnexpectedException('Unable to restore resource: Resource not updated');
            }

            try {
                $resource = $this->find($primary_key_id);
            } catch (DoesNotExistException) {
                throw new UnexpectedException('Unable to restore resource: Restored resource not found');
            }

            $this->onRestored($resource, $previous);
            $this->ormService->events->doEvent('orm.resource.restored', $resource, $previous);

            return $resource;

        });

    }

    /**
     * Delete a single existing or soft-deleted resource.
     *
     * If successful, the orm.resource.deleted event is executed.
     *
     * @param mixed $primary_key_id
     * @return bool
     * @throws UnexpectedException
     */
    public function hardDelete(mixed $primary_key_id): bool
    {

        if (!$this instanceof ResourceModel) {
            throw new UnexpectedException('Unable to hard-delete resource: Model must be instance of ResourceModel');
        }

        return $this->runAction(__FUNCTION__, function () use ($primary_key_id): bool {

            /*
             * Include soft-deleted resources in the next query.
             * This gets reset once the action ends.
             */

            $this->with_trashed = true;

            try {
                $resource = $this->find($primary_key_id);
            } catch (DoesNotExistException) {
                return false;
            }

            $this->onDeleting($resource);

            // Use the ResourceModel method to permanently delete

            return parent::performDelete($resource);

        });

    }

    /**
     * Hard-delete all soft-deleted resources deleted before a given timestamp.
     *
     * Resources are queried in chunks, and deleting actions and events are executed for each deleted resource.
     *
     * @param int $timestamp
     * @return void
     * @throws UnexpectedException
     */
    public function purgeTrashed(int $timestamp): void
    {

        if (!$this instanceof ResourceModel) {
            throw new UnexpectedException('Unable to purge trashed resources: Model must be instance of ResourceModel');
        }

        $this->runAction(__FUNCTION__, function () use ($timestamp): void {

            $datetime = date('Y-m-d H:i:s', $timestamp);
            $last_id = null;

            do {

                try {

                    $query = $this->newQuery()->table($this->table_name)
                        ->select($this->primary_key)
                        ->where($this->getDeletedAtField(), Query::OPERATOR_LESS_THAN, $datetime)
                        ->orderBy([$this->primary_key])
                        ->limit(self::PURGE_CHUNK_SIZE);

                    if ($last_id !== null) {
                        $query->where($this->primary_key, Query::OPERATOR_GREATER_THAN, $last_id);
                    }

                    $results = $this->ormService->timeQuery(fn() => $query->get());

                } catch (QueryException) {
                    throw new UnexpectedException('Unable to purge trashed resources: Error building query');
                }

                foreach ($results as $result) {
                    $last_id = $result[$this->primary_key];
                    $this->hardDelete($this->binaryToUuidFields($result)[$this->primary_key]);
                }

            } while (count($results) == self::PURGE_CHUNK_SIZE);

        });

    }

    /**
     * Quietly hard-delete all soft-deleted resources deleted before a given timestamp.
     *
     * All deletes are performed in the same database query, so deleting actions and events are not executed.
     *
     * @param int $timestamp
     * @return void
     * @throws UnexpectedException
     */
    public function purgeTrashedQuietly(int $timestamp): void
    {

        if (!$this instanceof ResourceModel) {
            throw new UnexpectedException('Unable to quietly purge trashed resources: Model must be instance of ResourceModel');
        }

        $this->runAction(__FUNCTION__, function () use ($timestamp): void {

            try {

                $this->ormService->db->query('DELETE FROM ' . Identifier::quote($this->table_name) . ' WHERE ' . Identifier::quote($this->getDeletedAtField()) . ' < :date', [
                    'date' => date('Y-m-d H:i:s', $timestamp)
                ]);

            } catch (QueryException) {
                throw new UnexpectedException('Unable to quietly purge trashed resources: Error building query');
            }

        });

    }

    /*
     * |--------------------------------------------------------------------------
     * | Actions
     * |--------------------------------------------------------------------------
     */

    /**
     * Actions to perform after a resource has been soft-deleted.
     *
     * @param OrmResource $resource
     * @return void
     */
    protected function onTrashed(OrmResource $resource): void
    {

    }

    /**
     * Actions to perform before a resource is restored.
     *
     * @param OrmResource $resource
     * @return void
     */
    protected function onRestoring(OrmResource $resource): void
    {

    }

    /**
     * Actions to perform after a resource has been restored.
     *
     * @param OrmResource $resource (Newly updated resource)
     * @param OrmResource $previous (Previously existing resource)
     * @return void
     */
    protected function onRestored(OrmResource $resource, OrmResource $previous): void
    {

    }

}
