<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\OrmCollection;
use Bayfront\BonesService\Orm\Tests\Support\Models\UsersModel;
use Bayfront\BonesService\Orm\Tests\Support\TestOrm;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;
use PHPUnit\Framework\TestCase;

class OrmCollectionTest extends TestCase
{

    /**
     * Create a collection for a request, without executing a query.
     *
     * @param array $request (Array representing the $_GET superglobal variable)
     * @return OrmCollection
     */
    private function collection(array $request): OrmCollection
    {
        $model = new UsersModel(TestOrm::service());
        return new OrmCollection($model, $model->newQuery(), new QueryParser($request), [], null);
    }

    public function testAggregateCannotBeUsedWithGroup(): void
    {

        $collection = $this->collection([
            'aggregate' => [
                ['COUNT' => '*']
            ],
            'group' => 'tenant'
        ]);

        $this->expectException(InvalidRequestException::class);
        $collection->getAggregate();

    }

    public function testGroupWithoutAggregateReturnsNoAggregates(): void
    {

        $collection = $this->collection([
            'group' => 'tenant'
        ]);

        $this->assertSame([], $collection->getAggregate());

    }

}
