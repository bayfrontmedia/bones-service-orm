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

## [1.10.0] - 2026.12.29

### Added

- Added `has_more` to the `results` array returned by `OrmCollection::getPagination()` for cursor pagination.
- Added optional `$has_more` parameter to the `OrmCollection` constructor.

### Changed

- **Breaking:** `before` and `after` cursors follow the sort order in `ResourceModel::list()`.
When sorting descending, `after` lists the next page and `before` lists the previous page. 
Previously, `after` always listed greater values and `before` always listed lesser values.
- **Breaking:** `before` lists the resources closest to the cursor, instead of the first resources in the list.
- **Breaking:** Cursor pagination throws an `InvalidRequestException` when sorting by anything other than the 
cursor field.
- Cursor pagination is sorted by the cursor field by default, instead of the primary key.

## [1.9.0] - 2026.12.27

### Changed

- Database errors in `ResourceModel::list()` throw an `UnexpectedException` instead of a `PDOException`.
The `PDOException` is available as the previous exception.

### Fixed

- Fixed bug where filter, search and cursor values which are invalid for the database column
(e.g. an invalid date) threw a `PDOException` instead of an `InvalidRequestException` in `ResourceModel::list()`.
- Fixed bug where empty filter groups created an invalid query instead of throwing an `InvalidRequestException`.
- Fixed bug where `in` and `!in` filter arrays containing arrays or `null` did not throw an
`InvalidRequestException`.
- Fixed bug where `in` and `!in` filters with multiple values on binary fields were not converted to binary.
- Fixed bug where `null` and `!null` filters on binary fields threw an `InvalidRequestException` when their value
was a string.

## [1.8.0] - 2026.12.19

### Added

- Added PHPUnit tests, PHPStan analysis and a GitHub Actions workflow.
- Added optional `$cursors` parameter to the `OrmCollection` constructor.
- Added `doReset` and `primaryKeyFromBinary` methods to `ResourceModel` for use in traits.
- Added `orm.resource.read` event, executed when resources are read or listed.
- Added `ResourceModel::getRelatedFields()` method.
- Added `getProcessingTime` method to `OrmService` and `OrmCollection`.

### Changed

- Updated minimum PHP version to `8.2` and updated dependencies.
- Pagination constants are defined in `QueryParserInterface` instead of `QueryParser`,
so they exist for any `QueryParserInterface` implementation.
- Related filter and sort fields are resolved by the same method, and are limited to `max_related_depth`.
- Invalid field, sort, group and filter group formats in `ResourceModel::list()` and `ResourceModel::read()`,
and invalid `before`, `after`, `limit` and `page` values in `QueryParser`, throw an `InvalidRequestException`
instead of a `TypeError`.
- Cursors are strictly base64-decoded, so an invalid cursor throws an `InvalidRequestException`.
- Cursors are created from the unmodified database value of the cursor field.
- Results of the `SoftDeletes` trait check are cached per model.
- Improved performance of `ResourceModel::list()` by only converting related field columns to arrays,
and checking whether to remove the cursor field once per list instead of once per resource.
- Improved performance of `Castable::jsonDecode()` by decoding the JSON string once.
- Unique fields are checked using a single query in `ResourceModel::create()` and `ResourceModel::update()`,
instead of one query for each key.
- `OrmModel::newQuery()` returns a `Query` created by `Db::table()` (with no table defined, as before),
so the number and duration of its queries are recorded by the `Db` instance.
Query time no longer includes fetching and formatting results,
and queries built using `newQuery()` by models are included in the totals.
- Added array value types to docblocks.

### Fixed

- Fixed bug in `ResourceModel::list()` which allowed possible SQL injection with user-supplied JSON field names.
- Fixed bug where a failed `ResourceModel::upsert()` caused subsequent `create()` calls on the same instance
to skip unique field checks and overwrite existing resources.
- Fixed bug where `withTrashed()`, `onlyTrashed()` and the `onBegin`/`onComplete` state were not reset when an
exception was thrown.
- Fixed bug where the state used to build a `list()` query was not reset when an exception was thrown.
- Fixed bug where `getCount()` and `exists()` always returned `0`/`false` when using `onlyTrashed()`.
- Fixed bug where cursor pagination returned `null` cursors when the cursor field was not requested,
and did not work with binary cursor fields.
- Fixed bug in `HasNullableJsonField::updateNullableJsonField()` which removed existing values when updating
with an empty array, and returned an empty array instead of `null` when all keys were removed.
- Fixed bug in `SoftDeletes::purgeTrashed()` and `Prunable::prune()` with binary primary keys.
- Fixed bug where `onUpdated()` and the `orm.resource.updated` event received binary instead of UUID values
for binary fields.
- Fixed bug where filters on binary fields of related models were not converted to binary.
- Fixed PHP warning when converting an invalid UUID to binary.
- Fixed `TypeError` in `Castable::jsonDecode()` with valid JSON which is not an array or object.
- Fixed `OrmService` exception message and previous exception.
- Fixed bug where related models were created with the `OrmService` instance in the container instead of the
`OrmService` instance of the model they are related to.
- `UnexpectedException` thrown when a related model cannot be created now includes the previous exception.
- Fixed bug where `ResourceModel` remained in progress if its `onBegin` method threw an exception,
so `onBegin` and `onComplete` were not called by later methods.
- Fixed bug in `ResourceModel::list()` where related resources were filtered through the `onRead` method of both
the related model and the listed model, and a resource could be filtered twice by the same model.
Each resource is now filtered once by its own model, after its binary UUID fields are converted and its
related resources are processed. Models whose `onRead` method relied on also receiving related resources
should be reviewed.
- Fixed bug in `ResourceModel::list()` where the cursor field was removed from related resources of the same model.

### Security

- Values supplied by the request are always bound as parameters, including filter values, the search,
cursors and the primary key used by `ResourceModel::read()`, `find()` and `exists()`.
Previously, when Simple PDO strict mode was not enabled, a value which looked like a MySQL function
(such as `ROUND(column)`) was added to the query as-is. This allowed columns which are not readable to be
compared, and a resource to be read without its primary key. These values are now compared as text.
Use the [dynamic variables](docs/utilities/queryparserinterface.md#getfilter) of the `orm.query.filter` filter
for dates and times.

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