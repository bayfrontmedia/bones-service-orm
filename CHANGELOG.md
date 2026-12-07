<!--suppress MarkdownUnresolvedLinkLabel -->
# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

- `[Unreleased]` for upcoming features.
- `Added` for new features.
- `Changed` for changes in existing functionality.
- `Deprecated` for soon-to-be removed features.
- `Removed` for now removed features.
- `Fixed` for any bug fixes.
- `Security` in case of vulnerabilities

## [2.0.0] - Upcoming

### Added

- Added `ListQuery` class, which builds the query used by the `ResourceModel` `list()` method
- Added `max_aggregates` configuration and `ResourceModel` property to limit the number of aggregate functions per request (default `10`)
- Added `ResourceModel` methods `getCursorField`, `getRelatedFields`, `getBinaryFields`, `getSearchFields`, `getMaxRelatedDepth`, `getDefaultLimit`, `getMaxLimit`, `getMaxAggregates`, `getRelatedModel` and `getSoftDeleteField`
- Added overridable `ResourceModel::createRelatedModel()` method
- Added `ResourceModel::getScope()` method to define conditions (e.g. tenant) applied to every query which reads the model's resources, including related fields returned by `list()`
- Added `ResourceModel::getJoinConditions()` method
- Added PHPUnit tests

### Changed

- **Breaking:** Minimum PHP version is now `8.4`
- **Breaking:** Requires `bayfrontmedia/simple-pdo` `^6.0`, and therefore MySQL `8.0.19` or newer
- **Breaking:** Requires `bayfrontmedia/bones` `^6.0`
- **Breaking:** `ResourceModel` search only uses the model's `search_fields`. If none are defined, searching throws an `InvalidRequestException`
- **Breaking:** Soft-deleted related resources returned by `list()` are now returned with `null` fields, instead of excluding the parent resource.
  The `withTrashed()` and `onlyTrashed()` methods no longer apply to related resources
- **Breaking:** `onComplete()` is no longer called when an action throws an exception
- **Breaking:** `onUpdated()` and the `orm.resource.updated` event now receive the updated fields before UUID-binary conversion
- **Breaking:** Cursors are now the base64-encoded cursor field value exactly as stored in the database
- **Breaking:** `max_related_depth` is now applied consistently to fields, filters and sorting
- **Breaking:** Removed `ResourceModel::doBegin()` and `ResourceModel::doComplete()`. Traits should use `runAction()` instead
- **Breaking:** Removed `SoftDeletes::resetTrashedFilters()`. Soft-deletes now override the `ResourceModel` methods `applyReadScope`, `resetReadScope`, `performDelete` and `getSoftDeleteField`
- **Breaking:** `OrmCollection` constructor now receives the first and last cursors instead of the cursor field
- **Breaking:** `OrmCollection::getAggregate()` now throws an `InvalidRequestException` when aggregate functions are requested with `group`, instead of calculating them for the first group only
- Refactored `ResourceModel` for maintainability
- `prune()` and `purgeTrashed()` now query resources in chunks
- `prune()` now ignores resources which are already soft-deleted
- `list()` with `before` pagination and no sort now returns the results nearest the cursor
- `replicate()` no longer validates fields twice
- Duplicate key errors from the database are now thrown as `AlreadyExistsException`
- `QueryParser` now validates `limit` is numeric and cursors are strings
- `OrmCollection::getAggregate()` now returns numeric results as numbers without rounding, results with no matching rows as `0`, and other results (such as `MIN` and `MAX` of text or date columns) as provided by the database
- `OrmModel::newQuery()` now returns a query for the model's table, created with `Db::table()` so its query time is recorded, and accepts an optional table name

### Fixed

- Fixed `getCount()` and `exists()` always returning zero/false when using `onlyTrashed()`
- Fixed `onRead()` of the parent model being applied to related resources, and related resources being filtered through `onRead()` before UUID conversion
- Fixed binary UUID filters on related fields not being converted
- Fixed binary UUID values used with the `in` and `!in` filter operators not being converted
- Fixed cursor pagination when the cursor field is not requested or is a binary UUID field
- Fixed `getPagination()` total when using `GROUP BY`
- Fixed ambiguous column when using `GROUP BY` with related fields
- Fixed `OrmCollection::read()` not matching primary keys of a different type (e.g. `"5"` and `5`)
- Fixed `prune()` and `purgeTrashed()` with binary UUID primary keys
- Fixed `update()` with no fields to write
- Fixed `HasNullableJsonField::updateNullableJsonField()` returning `null` when the update array was empty
- Fixed `Castable::jsonDecode()` error with JSON which does not decode to an array
- Fixed `OrmService` exception message

### Security

- Fixed filters containing `_or` bypassing conditions added after them, such as soft-delete filtering and `onReading()` conditions
- Fixed SQL injection via JSON keys in requested fields
- Fixed SQL injection via filter, search, cursor and primary key values which resemble MySQL functions (requires `simple-pdo` `^6.0`)
- Fixed `withTrashed()`/`onlyTrashed()` remaining active, and upserts skipping unique field checks, after an action threw an exception
- Fixed related fields returned, filtered or sorted by `list()` not being restricted to the related model's scope (use `getScope()` instead of `onReading()` for tenant restrictions)
- Fixed `upsert()` overwriting an existing resource outside the model's scope or `onReading()` conditions

## [1.7.1] - 2026.11.26

### Fixed

- Fixed bug in `OrmCollection::getAggregate()` which allowed possible SQL injection with user-supplied input

## [1.7.0] - 2026.07.17

### Added

- Added ability to sort by nested properties in `ResourceModel` class

### Changed

- Miscellaneous improvements and cleanup of `ResourceModel` class

## [1.6.1] - 2026.04.23

### Fixed

- Fixed bug in `ResourceModel` where tables were being joined multiple times with different aliases when multiple
fields from the same related (foreign key) table were being queried

## [1.6.0] - 2026.03.05

### Added

- Added `binary_fields` property to `ResourceModel` to allow for automatic conversion of binary fields to UUIDs

## [1.5.0] - 2026.03.05

### Added

- Added support for nested filters up to `max_related_depth`

## [1.4.0] - 2026.02.24

### Added

- Added support for recursive joins in `ResourceModel`

## [1.3.1] - 2026.01.08

### Fixed

- Fixed bug in `ResourceModel` unique fields

## [1.3.0] - 2025.12.18

### Added

- Added `binToUuid` and `uuidToBin` methods to `Castable` trait

### Fixed

- Fixed bug in `ResourceModel` where `null` values were being compared for unique fields

## [1.2.1] - 2025.12.09

### Changed

- Updated dependencies
- Updated Symfony console depreciated `add` function to `addCommand`

## [1.2.0] - 2025.11.06

### Changed

- Updated `HasNullableJsonField` to not dot arrays
- Updated `jsonDecode` method of `Castable` trait to order keys alphabetically
- Updated `ResourceModel` to allow filtering by related fields
- Updated documentation

### Removed

- Removed `getNullableJsonField` method in `HasNullableJsonField` trait. 
  More than one field may exist in the same model.

### Fixed

- Fixed bugs in `ResourceModel`
  - Added table aliases to joined tables
  - Ignore checking uniqueness when value is `null`
  - ...and others

## [1.1.2] - 2025.06.18

### Fixed

- Fixed bug in `ResourceModel` by assigning aliases to foreign keys

## [1.1.1] - 2025.06.18

### Added

- Added key validation in `HasNullableJsonField` trait

## [1.1.0] - 2025.05.27

### Added

- Added `getNullableJsonField` method in `HasNullableJsonField` trait

### Changed

- Updated `updateNullableJsonField` method in `HasNullableJsonField` trait to properly query the correct meta field

## [1.0.2] - 2025.03.07

### Fixed

- Fixed bug merging meta in `HasNullableJsonField` trait

## [1.0.1] - 2025.02.07

### Fixed

- Fixed bug in `HasNullableJsonField` trait

## [1.0.0] - 2025.01.09

### Added

- Initial release