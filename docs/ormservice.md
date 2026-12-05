# [ORM service](README.md) > OrmService class

The `Bayfront\BonesService\Orm\OrmService` class contains the following Bones services:

- [EventService](https://github.com/bayfrontmedia/bones/blob/master/docs/services/events.md) as `$this->events`
- [FilterService](https://github.com/bayfrontmedia/bones/blob/master/docs/services/filters.md) as `$this->filters`
- [Db](https://github.com/bayfrontmedia/bones/blob/master/docs/services/db.md) as `$this->db`

Methods include:

- [getConfig](#getconfig)
- [timeQuery](#timequery)

## getConfig

**Description:**

Get ORM service configuration value in dot notation.

**Parameters:**

- `$key = ''` (string): Key to return in dot notation
- `$default = null` (mixed): Default value to return if not existing

**Returns:**

- (mixed)

## timeQuery

**Description:**

Execute a callable which queries the database, and record the query time.

Queries executed by the `Db` class record their own query time.
This method is used for queries executed by the [Query](https://github.com/bayfrontmedia/simple-pdo/blob/master/docs/query-builder.md) class.

**Parameters:**

- `$callback` (callable)

**Returns:**

- (mixed): Value returned by the callable

**Example:**

```php
$results = $ormService->timeQuery(fn() => $query->get());
```
