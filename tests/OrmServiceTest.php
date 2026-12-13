<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Filters\OrmServiceFilters;

class OrmServiceTest extends OrmTestCase
{

    public function testGetConfig(): void
    {
        $this->assertSame(100, $this->ormService->getConfig('resource.default_limit'));
        $this->assertSame('default', $this->ormService->getConfig('invalid', 'default'));
    }

    private function filter(OrmServiceFilters $filters, string $value): string
    {
        $filtered = $filters->dynamicVariables($value);
        $this->assertIsString($filtered);
        return $filtered;
    }

    public function testDynamicVariables(): void
    {

        $filters = new OrmServiceFilters();

        $this->assertSame(5, $filters->dynamicVariables(5));
        $this->assertSame(date('Y-m-d'), $filters->dynamicVariables('$DATE'));
        $this->assertSame(date('Y-m-d', strtotime('+1 day')), $filters->dynamicVariables('$DATE(+1 day)'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $this->filter($filters, '$DATETIME'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $this->filter($filters, '$DATETIME(-1 hour)'));
        $this->assertMatchesRegularExpression('/^\d+$/', $this->filter($filters, '$TIME'));
        $this->assertMatchesRegularExpression('/^\d+$/', $this->filter($filters, '$TIME(+1 hour)'));

        // Applied to list filter values

        $this->assertSame(date('Y-m-d'), $this->ormService->filters->doFilter('orm.query.filter', '$DATE'));

    }

}
