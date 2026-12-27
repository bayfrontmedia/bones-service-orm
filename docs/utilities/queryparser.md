# [ORM service](../README.md) > QueryParser

The `Bayfront\BonesService\Orm\Utilities\Parsers\QueryParser` implements
[QueryParserInterface](queryparserinterface.md), and is used in the [list](../models/resourcemodel.md#list) 
method of a `ResourceModel`.

The `QueryParser` is used to parse a query from an array.
An array is required to be passed to its constructor.

## Example

Example array syntax is shown below. 

```php
$query = [
    'fields' => [ // Fields
        'name',
        'description',
        'tenant.*',
        'tenant.owner.meta->name_first',
        'tenant.owner.email',
    ],
    'filter' => [ // Filter
        [
            'created_at' => [
                'gt' => '$DATE(- 1 year)',
            ]
        ],
        [
            '_or' => [
                [
                    'description' => [
                        'null' => true,
                    ]
                ]
            ]
        ]
    ],
    'search' => 'term', // Case-insensitive search
    'sort' => [ // Sort by
        '-name',
    ],
    'group' => [ // Group by
        'tenant',
    ],
    'limit' => 2, // Limit
    'pagination' => 'page', // Pagination type
    'page' => 2, // Pagination method (use only one)
    'before' => 'ENCODED_STRING', // Pagination method (use only one)
    'after' => 'ENCODED_STRING', // Pagination method (use only one)
    'aggregate' => [ // Aggregate functions
        [
            'COUNT' => '*',
        ],
        [
            'SUM' => 'charged_amount',
        ]
    ],
];
```

An example querying a model for the fields `id`, `email` and `created_at` whose `created_at` field is within the past year:

```php
$query = $users->list(new QueryParser([
    'fields' => [
        'id',
        'email',
        'created_at'
    ],
    'filter' => [
        [
            'created_at' => [
                'gt' => '$DATETIME(-1 year)'
            ]
        ]
    ]
]));

$results = $query->list();
```

**Note:** Filters can be applied at any level of related fields, including deeply nested relationships 
(e.g., `tenant.owner.name`) up to the [max_related_depth](../models/resourcemodel.md#max_related_depth). The necessary `JOIN` aliases are automatically created when filtering.

Filter groups (`_and` and `_or`) must contain at least one condition, 
and arrays used with the `in` and `!in` operators cannot contain arrays or `null`. 
Otherwise, an `InvalidRequestException` is thrown when listing resources.

To simplify sending queries via an HTTP request, 
all single dimensional arrays (`fields`, `sort` and `group`) can be defined as a comma-separated string.
Also, all multidimensional arrays (`filter` and `aggregate`) can be defined as a JSON-encoded string.

For example, the above query sent via an HTTP request parameters could be: 

```
?fields=id,email,created_at&filter=[{"created_at":{"gt":"$DATETIME(-1 year)"}}]
```