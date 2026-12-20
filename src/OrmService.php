<?php /** @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection */

namespace Bayfront\BonesService\Orm;

use Bayfront\ArrayHelpers\Arr;
use Bayfront\Bones\Abstracts\Service;
use Bayfront\Bones\Application\Services\Events\EventService;
use Bayfront\Bones\Application\Services\Filters\FilterService;
use Bayfront\Bones\Exceptions\ServiceException;
use Bayfront\BonesService\Orm\Events\OrmServiceEvents;
use Bayfront\BonesService\Orm\Exceptions\OrmServiceException;
use Bayfront\BonesService\Orm\Filters\OrmServiceFilters;
use Bayfront\SimplePdo\Db;

class OrmService extends Service
{

    public EventService $events;
    public FilterService $filters;
    public Db $db;
    /** @var array<mixed> */
    private array $config;

    /**
     * The container will resolve any dependencies.
     * EventService is required by the abstract service.
     *
     * @param EventService $events
     * @param FilterService $filters
     * @param Db $db
     * @param array<mixed> $config
     * @throws OrmServiceException
     */

    public function __construct(EventService $events, FilterService $filters, Db $db, array $config = [])
    {
        $this->events = $events;
        $this->filters = $filters;
        $this->db = $db;
        $this->config = $config;

        parent::__construct($events);

        // Enqueue events

        try {
            $this->events->addSubscriptions(new OrmServiceEvents());
        } catch (ServiceException $e) {
            throw new OrmServiceException('Unable to start OrmService: ' . $e->getMessage(), $e->getCode(), $e);
        }

        // Enqueue filters

        try {
            $this->filters->addSubscriptions(new OrmServiceFilters());
        } catch (ServiceException $e) {
            throw new OrmServiceException('Unable to start OrmService: ' . $e->getMessage(), $e->getCode(), $e);
        }

        $this->events->doEvent('orm.start', $this);

    }

    /*
     * |--------------------------------------------------------------------------
     * | Processing time
     * |--------------------------------------------------------------------------
     */

    private int $processing_depth = 0; // Number of actions in progress
    private float $processing_start = 0; // hrtime (nanoseconds) when the outermost action began
    private float $processing_query_start = 0; // Db query time (seconds) when the outermost action began
    private float $processing_time = 0; // Total processing time (seconds)

    /**
     * Begin timing an action.
     * Only the outermost action is timed, so nested actions (such as those of related models) are not counted twice.
     *
     * Used internally by ResourceModel.
     *
     * @return void
     */
    public function startProcessing(): void
    {

        if ($this->processing_depth === 0) {
            $this->processing_start = (float)hrtime(true);
            $this->processing_query_start = $this->db->getQueryTime(9);
        }

        $this->processing_depth++;

    }

    /**
     * End timing an action.
     * When the outermost action ends, its duration excluding database query time is added to the processing time.
     *
     * Used internally by ResourceModel.
     *
     * @return void
     */
    public function stopProcessing(): void
    {

        if ($this->processing_depth === 0) {
            return;
        }

        $this->processing_depth--;

        if ($this->processing_depth === 0) {

            $elapsed = ((float)hrtime(true) - $this->processing_start) / 1e9;
            $query_time = $this->db->getQueryTime(9) - $this->processing_query_start;

            $this->processing_time += max(0, $elapsed - $query_time);

        }

    }

    /**
     * Get total time elapsed in seconds for ORM processing,
     * excluding the time of database queries (see Db::getQueryTime).
     *
     * This includes building queries and processing their results,
     * including hooks (such as onRead) and events executed by ResourceModel methods.
     *
     * @param int $decimals
     * @return float
     */
    public function getProcessingTime(int $decimals = 3): float
    {
        return round($this->processing_time, $decimals);
    }

    /**
     * Get ORM service configuration value in dot notation.
     *
     * @param string $key (Key to return in dot notation)
     * @param mixed|null $default (Default value to return if not existing)
     * @return mixed
     */
    public function getConfig(string $key = '', mixed $default = null): mixed
    {
        return Arr::get($this->config, $key, $default);
    }

}