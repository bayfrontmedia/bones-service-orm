<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\DoesNotExistException;
use Bayfront\BonesService\Orm\Tests\Fixtures\SlowTenants;
use Bayfront\BonesService\Orm\Tests\Fixtures\SlowTenantUsers;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;
use Closure;
use RuntimeException;

/**
 * Processing time is the duration of ResourceModel actions, excluding database query time.
 */
class ProcessingTimeTest extends OrmTestCase
{

    private const DELAY = 20000; // Microseconds
    private const DELAY_SECONDS = 0.02;

    private SlowTenants $tenants;

    protected function setUp(): void
    {
        parent::setUp();
        SlowTenants::reset();
        $this->tenants = new SlowTenants($this->ormService);
        $this->tenants->create(['name' => 'Acme']);
    }

    protected function tearDown(): void
    {
        SlowTenants::reset();
        parent::tearDown();
    }

    /**
     * Run function and return its elapsed time, and the change in processing and query time (seconds).
     *
     * @param Closure $function
     * @return array{elapsed: float, processing: float, query: float}
     */
    private function measure(Closure $function): array
    {

        $processing = $this->ormService->getProcessingTime(9);
        $query = $this->ormService->db->getQueryTime(9);
        $start = hrtime(true);

        try {
            $function();
        } catch (DoesNotExistException|RuntimeException) {
        }

        return [
            'elapsed' => (hrtime(true) - $start) / 1e9,
            'processing' => $this->ormService->getProcessingTime(9) - $processing,
            'query' => $this->ormService->db->getQueryTime(9) - $query
        ];

    }

    public function testIncludesHooksAndExcludesQueries(): void
    {

        SlowTenants::$read_delay = self::DELAY;

        $time = $this->measure(fn() => $this->tenants->read(1));

        $this->assertGreaterThanOrEqual(self::DELAY_SECONDS, $time['processing']);
        $this->assertLessThan(self::DELAY_SECONDS, $time['query']);
        $this->assertLessThanOrEqual($time['elapsed'], $time['processing'] + $time['query']);

    }

    public function testIncludesOnComplete(): void
    {

        SlowTenants::$complete_delay = self::DELAY;

        $time = $this->measure(fn() => $this->tenants->getCount());

        $this->assertGreaterThanOrEqual(self::DELAY_SECONDS, $time['processing']);

    }

    public function testNestedActionsAreCountedOnce(): void
    {

        // Related field check calls SlowTenants::exists(), within SlowTenantUsers::create()

        SlowTenants::$begin_delay = self::DELAY;

        $users = new SlowTenantUsers($this->ormService);

        $time = $this->measure(fn() => $users->create(['name' => 'Alice', 'email' => 'alice@example.com', 'tenant' => 1]));

        $this->assertGreaterThanOrEqual(self::DELAY_SECONDS, $time['processing']);
        $this->assertLessThanOrEqual($time['elapsed'], $time['processing'] + $time['query']);

    }

    public function testActionWhichThrows(): void
    {

        SlowTenants::$begin_delay = self::DELAY;

        $time = $this->measure(fn() => $this->tenants->read(99));

        $this->assertGreaterThanOrEqual(self::DELAY_SECONDS, $time['processing']);

        // Timing is not left in progress

        SlowTenants::reset();

        $time = $this->measure(fn() => $this->tenants->read(1));

        $this->assertGreaterThan(0, $time['processing']);
        $this->assertLessThan(self::DELAY_SECONDS, $time['processing']);

    }

    public function testOnBeginWhichThrows(): void
    {

        SlowTenants::$begin_throws = true;

        try {
            $this->tenants->read(1);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame('onBegin', $e->getMessage());
        }

        // State is reset, so the next action is timed, and onBegin is called again

        SlowTenants::reset();
        SlowTenants::$read_delay = self::DELAY;

        $time = $this->measure(fn() => $this->tenants->read(1));

        $this->assertGreaterThanOrEqual(self::DELAY_SECONDS, $time['processing']);

    }

    public function testOrmCollection(): void
    {

        $collection = $this->tenants->list(new QueryParser([]));

        $this->assertGreaterThan(0, $collection->getProcessingTime(9));
        $this->assertSame($this->ormService->getProcessingTime(9), $collection->getProcessingTime(9));
        $this->assertSame($this->ormService->db->getQueryTime(9), $collection->getQueryTime(9));

    }

}
