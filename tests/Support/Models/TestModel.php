<?php

namespace Bayfront\BonesService\Orm\Tests\Support\Models;

use Bayfront\BonesService\Orm\Models\ResourceModel;
use Bayfront\BonesService\Orm\Tests\Support\StopQueryException;
use Bayfront\SimplePdo\Query;

/**
 * Base model for tests.
 *
 * The onReading method captures the query and, unless $stop_reading is false,
 * throws a StopQueryException, so the query is never executed.
 */
abstract class TestModel extends ResourceModel
{

    public bool $stop_reading = true;
    public ?Query $captured = null;
    public array $begun = [];
    public array $completed = [];

    protected function createRelatedModel(string $namespaced_class): ResourceModel
    {
        return new $namespaced_class($this->ormService);
    }

    protected function onReading(Query $query): Query
    {
        $this->captured = $query;

        if ($this->stop_reading) {
            throw new StopQueryException();
        }

        return $query;
    }

    protected function onBegin(string $function): void
    {
        $this->begun[] = $function;
    }

    protected function onComplete(string $function): void
    {
        $this->completed[] = $function;
    }

}
