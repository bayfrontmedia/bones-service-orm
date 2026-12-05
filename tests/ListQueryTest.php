<?php

namespace Bayfront\BonesService\Orm\Tests;

use Bayfront\BonesService\Orm\Exceptions\InvalidRequestException;
use Bayfront\BonesService\Orm\Models\ResourceModel;
use Bayfront\BonesService\Orm\Tests\Support\Models\PostsModel;
use Bayfront\BonesService\Orm\Tests\Support\Models\TasksModel;
use Bayfront\BonesService\Orm\Tests\Support\Models\TenantsModel;
use Bayfront\BonesService\Orm\Tests\Support\Models\UsersModel;
use Bayfront\BonesService\Orm\Tests\Support\TestOrm;
use Bayfront\BonesService\Orm\Utilities\ListQuery;
use Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser;
use Bayfront\SimplePdo\Query;
use Bayfront\StringHelpers\Str;
use PHPUnit\Framework\TestCase;

class ListQueryTest extends TestCase
{

    /**
     * Build a list query for a model.
     *
     * @param ResourceModel $model
     * @param array $request (Array representing the $_GET superglobal variable)
     * @return array (ListQuery, built Query)
     */
    private function build(ResourceModel $model, array $request): array
    {
        $list_query = new ListQuery($model, $model->newQuery()->table($model->getTableName()), new QueryParser($request));
        return [$list_query, $list_query->build()];
    }

    /**
     * Build a list query and return the query.
     *
     * @param ResourceModel $model
     * @param array $request
     * @return Query
     */
    private function query(ResourceModel $model, array $request): Query
    {
        return $this->build($model, $request)[1];
    }

    private function users(array $config = []): UsersModel
    {
        return new UsersModel(TestOrm::service($config));
    }

    /*
     * |--------------------------------------------------------------------------
     * | Fields
     * |--------------------------------------------------------------------------
     */

    public function testSelectsAllReadableFieldsByDefault(): void
    {

        $query = $this->query($this->users(), []);

        $this->assertSame('SELECT `users`.`id`, `users`.`name`, `users`.`email`, `users`.`meta`, `users`.`tenant`, `users`.`created_at` FROM `users` ORDER BY `users`.`id` ASC LIMIT 100 OFFSET 0', $query->getLastQuery());

    }

    public function testCursorFieldIsAlwaysSelected(): void
    {

        $query = $this->query($this->users(), [
            'fields' => 'name'
        ]);

        $this->assertStringStartsWith('SELECT `users`.`name`, `users`.`id` FROM', $query->getLastQuery());

    }

    public function testRelatedTableIsJoinedOnceAndExcludesSoftDeleted(): void
    {

        [$list_query, $query] = $this->build($this->users(), [
            'fields' => 'name,tenant.name,tenant.id'
        ]);

        $sql = $query->getLastQuery();

        $this->assertStringContainsString('SELECT `users`.`name`, `t1`.`name` AS `_orm_1`, `t1`.`id` AS `_orm_2`, `users`.`id` FROM `users`', $sql);
        $this->assertStringContainsString(' LEFT JOIN `tenants` AS `t1` ON `users`.`tenant` = `t1`.`id` AND `t1`.`deleted_at` IS NULL', $sql);
        $this->assertSame(1, substr_count($sql, 'JOIN'));

        $this->assertSame([
            'name' => 'Jane',
            'id' => 1,
            'tenant' => [
                'name' => 'Acme',
                'id' => 5
            ]
        ], $list_query->formatResult([
            'name' => 'Jane',
            '_orm_1' => 'Acme',
            '_orm_2' => 5,
            'id' => 1
        ]));

    }

    public function testRelatedTableIsJoinedWithinScope(): void
    {

        $query = $this->query(new TasksModel(TestOrm::service()), [
            'fields' => 'title,project.name',
            'filter' => [
                [
                    'project.name' => [
                        'eq' => 'Secret'
                    ]
                ]
            ]
        ]);

        $this->assertStringContainsString(' LEFT JOIN `projects` AS `p1` ON `tasks`.`project` = `p1`.`id` AND `p1`.`tenant_id` = ? WHERE (`p1`.`name` = ?)', $query->getLastQuery());
        $this->assertSame([7, 'Secret'], $query->getLastParameters());

    }

    public function testNestedRelatedFieldsAreJoinedFromTheirParentAlias(): void
    {

        $sql = $this->query($this->users(), [
            'fields' => 'tenant.owner.name'
        ])->getLastQuery();

        $this->assertStringContainsString('`u2`.`name` AS `_orm_1`', $sql);
        $this->assertStringContainsString(' LEFT JOIN `tenants` AS `t1` ON `users`.`tenant` = `t1`.`id` AND `t1`.`deleted_at` IS NULL LEFT JOIN `users` AS `u2` ON `t1`.`owner` = `u2`.`id`', $sql);

    }

    public function testWildcardSelectsRelatedFields(): void
    {

        $sql = $this->query($this->users(), [
            'fields' => '*.*'
        ])->getLastQuery();

        $this->assertStringContainsString('`t1`.`id` AS `_orm_1`, `t1`.`name` AS `_orm_2`, `t1`.`owner` AS `_orm_3`', $sql);
        $this->assertStringNotContainsString('`users`.`tenant`', strstr($sql, ' FROM ', true)); // Related column is not selected

    }

    public function testRelatedFieldDepthIsLimited(): void
    {

        $this->expectException(InvalidRequestException::class);

        $this->query($this->users(), [
            'fields' => 'tenant.owner.tenant.name'
        ]);

    }

    public function testInvalidFieldIsRejected(): void
    {

        $this->expectException(InvalidRequestException::class);

        $this->query($this->users(), [
            'fields' => 'password'
        ]);

    }

    public function testJsonFieldIsSelected(): void
    {

        $sql = $this->query($this->users(), [
            'fields' => 'meta->address->city'
        ])->getLastQuery();

        $this->assertStringContainsString("`users`.`meta`->>'$.address.city'", $sql);

    }

    public function testInvalidJsonKeyIsRejected(): void
    {

        $this->expectException(InvalidRequestException::class);

        $this->query($this->users(), [
            'fields' => "meta->a'||(SELECT(password)FROM(users)LIMIT(1))||'"
        ]);

    }

    /*
     * |--------------------------------------------------------------------------
     * | Filter
     * |--------------------------------------------------------------------------
     */

    public function testFilterIsGrouped(): void
    {

        // Example 1 of the QueryParserInterface getFilter documentation

        $query = $this->query($this->users(), [
            'filter' => [
                [
                    'name' => [
                        'sw' => 'N'
                    ],
                    '_or' => [
                        [
                            '_and' => [
                                [
                                    'name' => [
                                        'sw' => 'S'
                                    ]
                                ],
                                [
                                    'email' => [
                                        '!null' => true
                                    ]
                                ]
                            ]
                        ]
                    ]
                ]
            ]
        ]);

        $this->assertStringContainsString(' WHERE (BINARY `users`.`name` LIKE ? OR (BINARY `users`.`name` LIKE ? AND `users`.`email` IS NOT NULL)) ORDER BY', $query->getLastQuery());
        $this->assertSame(['N%', 'S%'], $query->getLastParameters());

    }

    public function testFilterSeparateGroups(): void
    {

        // Example 2 of the QueryParserInterface getFilter documentation (shortened)

        $query = $this->query($this->users(), [
            'filter' => [
                [
                    'name' => [
                        'eq' => 'Johnson'
                    ]
                ],
                [
                    '_or' => [
                        [
                            '_and' => [
                                [
                                    'name' => [
                                        'eq' => 'Anderson'
                                    ]
                                ],
                                [
                                    'email' => [
                                        'eq' => 'a@example.com'
                                    ]
                                ]
                            ]
                        ]
                    ]
                ]
            ]
        ]);

        $this->assertStringContainsString(' WHERE (`users`.`name` = ? OR (`users`.`name` = ? AND `users`.`email` = ?)) ORDER BY', $query->getLastQuery());

    }

    public function testFilterStartingWithGroup(): void
    {

        $query = $this->query($this->users(), [
            'filter' => [
                [
                    '_or' => [
                        [
                            '_and' => [
                                [
                                    'name' => [
                                        'eq' => 'A'
                                    ]
                                ],
                                [
                                    'email' => [
                                        'eq' => 'B'
                                    ]
                                ]
                            ]
                        ]
                    ]
                ]
            ]
        ]);

        $this->assertStringContainsString(' WHERE ((`users`.`name` = ? AND `users`.`email` = ?)) ORDER BY', $query->getLastQuery());

    }

    public function testFilterByRelatedField(): void
    {

        $sql = $this->query($this->users(), [
            'filter' => [
                [
                    'tenant.owner.name' => [
                        'eq' => 'Jane'
                    ]
                ]
            ]
        ])->getLastQuery();

        $this->assertStringContainsString(' WHERE (`u2`.`name` = ?)', $sql);
        $this->assertSame(2, substr_count($sql, 'LEFT JOIN'));

    }

    public function testFilterValuesAreAlwaysBound(): void
    {

        $query = $this->query($this->users(), [
            'filter' => [
                [
                    'name' => [
                        'eq' => 'GREATEST((SELECT 1),0)'
                    ]
                ]
            ]
        ]);

        $this->assertStringContainsString('`users`.`name` = ?', $query->getLastQuery());
        $this->assertSame(['GREATEST((SELECT 1),0)'], $query->getLastParameters());

    }

    public function testFilterDynamicVariables(): void
    {

        $query = $this->query($this->users(), [
            'filter' => [
                [
                    'created_at' => [
                        'lt' => '$DATE'
                    ]
                ]
            ]
        ]);

        $this->assertSame([date('Y-m-d')], $query->getLastParameters());

    }

    public function testBinaryFilterValuesAreConverted(): void
    {

        $uuid_1 = Str::uuid7();
        $uuid_2 = Str::uuid7();

        $query = $this->query(new PostsModel(TestOrm::service()), [
            'filter' => [
                [
                    'author.id' => [
                        'eq' => $uuid_1
                    ]
                ],
                [
                    'id' => [
                        'in' => $uuid_1 . ',' . $uuid_2
                    ]
                ]
            ]
        ]);

        $this->assertStringContainsString(' WHERE (`a1`.`id` = ? AND `posts`.`id` IN (?,?))', $query->getLastQuery());
        $this->assertSame([
            Str::uuidToBin($uuid_1),
            Str::uuidToBin($uuid_1),
            Str::uuidToBin($uuid_2)
        ], $query->getLastParameters());

    }

    public function testInvalidFilterFieldIsRejected(): void
    {

        $this->expectException(InvalidRequestException::class);

        $this->query($this->users(), [
            'filter' => [
                [
                    'password' => [
                        'eq' => 'x'
                    ]
                ]
            ]
        ]);

    }

    public function testInvalidFilterValueIsRejected(): void
    {

        $this->expectException(InvalidRequestException::class);

        $this->query($this->users(), [
            'filter' => [
                [
                    'name' => [
                        'eq' => ['x']
                    ]
                ]
            ]
        ]);

    }

    /*
     * |--------------------------------------------------------------------------
     * | Search, sort and group
     * |--------------------------------------------------------------------------
     */

    public function testSearchUsesSearchFields(): void
    {

        $query = $this->query($this->users(), [
            'search' => 'JANE'
        ]);

        $this->assertStringContainsString(' WHERE (LOWER(`users`.`name`) LIKE ? OR LOWER(`users`.`email`) LIKE ?)', $query->getLastQuery());
        $this->assertSame(['%jane%', '%jane%'], $query->getLastParameters());

    }

    public function testSearchRequiresSearchFields(): void
    {

        $this->expectException(InvalidRequestException::class);

        $this->query(new TenantsModel(TestOrm::service()), [
            'search' => 'x'
        ]);

    }

    public function testSortByRelatedField(): void
    {

        $sql = $this->query($this->users(), [
            'sort' => '-tenant.name,name'
        ])->getLastQuery();

        $this->assertStringContainsString(' ORDER BY `t1`.`name` DESC, `users`.`name` ASC', $sql);

    }

    public function testInvalidSortFieldIsRejected(): void
    {

        $this->expectException(InvalidRequestException::class);

        $this->query($this->users(), [
            'sort' => 'tenant.password'
        ]);

    }

    public function testGroupFieldIsQualified(): void
    {

        $sql = $this->query($this->users(), [
            'group' => 'tenant'
        ])->getLastQuery();

        $this->assertStringContainsString(' GROUP BY `users`.`tenant`', $sql);

    }

    /*
     * |--------------------------------------------------------------------------
     * | Limit and pagination
     * |--------------------------------------------------------------------------
     */

    public function testLimitCannotExceedMaxLimit(): void
    {

        $this->expectException(InvalidRequestException::class);

        $this->query($this->users([
            'resource' => [
                'max_limit' => 10
            ]
        ]), [
            'limit' => 11
        ]);

    }

    public function testUnlimitedUsesMaxLimit(): void
    {

        [$list_query] = $this->build($this->users([
            'resource' => [
                'max_limit' => 10
            ]
        ]), [
            'limit' => -1
        ]);

        $this->assertSame(10, $list_query->getLimit());

    }

    public function testPageOffset(): void
    {

        $sql = $this->query($this->users(), [
            'limit' => 20,
            'page' => 3
        ])->getLastQuery();

        $this->assertStringEndsWith(' LIMIT 20 OFFSET 40', $sql);

    }

    public function testBeforeCursorIsReversed(): void
    {

        [$list_query, $query] = $this->build($this->users(), [
            'before' => base64_encode('50')
        ]);

        $this->assertTrue($list_query->isReversed());
        $this->assertStringContainsString(' WHERE `users`.`id` < ? ORDER BY `users`.`id` DESC', $query->getLastQuery());
        $this->assertSame(['50'], $query->getLastParameters());

    }

    public function testAfterCursorSortsByCursorField(): void
    {

        [$list_query, $query] = $this->build($this->users(), [
            'after' => base64_encode('50')
        ]);

        $this->assertFalse($list_query->isReversed());
        $this->assertStringContainsString(' WHERE `users`.`id` > ? ORDER BY `users`.`id` ASC', $query->getLastQuery());

    }

    public function testInvalidCursorIsRejected(): void
    {

        $this->expectException(InvalidRequestException::class);

        $this->query($this->users(), [
            'after' => '!!not-base64!!'
        ]);

    }

}
