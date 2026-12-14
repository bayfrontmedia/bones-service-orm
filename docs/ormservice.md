# [ORM service](README.md) > OrmService class

The `Bayfront\BonesService\Orm\OrmService` class contains the following Bones services:

- [EventService](https://github.com/bayfrontmedia/bones/blob/master/docs/services/events.md) as `$this->events`
- [FilterService](https://github.com/bayfrontmedia/bones/blob/master/docs/services/filters.md) as `$this->filters`
- [Db](https://github.com/bayfrontmedia/bones/blob/master/docs/services/db.md) as `$this->db`

Methods include:

- [getConfig](#getconfig)
- [getProcessingTime](#getprocessingtime)

## getConfig

**Description:**

Get ORM service configuration value in dot notation.

**Parameters:**

- `$key = ''` (string): Key to return in dot notation
- `$default = null` (mixed): Default value to return if not existing

**Returns:**

- (mixed)

## getProcessingTime

**Description:**

Get total time elapsed in seconds for ORM processing, excluding the time of database queries.

This is the time spent by `ResourceModel` methods (such as `create`, `read`, `list`, `update` and `delete`)
building queries and processing their results, including hooks (such as `onRead`) and [events](events.md).
Database query time is available using the `getQueryTime` method of the `Db` instance.

Nested methods (such as when a related model is checked or read) are only counted once.
Time spent outside of these methods (such as by [OrmCollection](ormcollection.md) methods after a list is returned) is not included.

**Parameters:**

- `$decimals = 3` (int)

**Returns:**

- (float)
