# [ORM service](../README.md) > [Models](README.md) > ResourceModel

The `Bayfront\BonesService\Orm\Models\ResourceModel` requires an [OrmService](../ormservice.md) instance to be passed
to the constructor, and extends [OrmModel](ormmodel.md).

All resource models require a [primary key](#primary_key) and a unique, 
sequential field to use for [cursor-based pagination](#cursor_field).
The same field can be used for both values.

A `ResourceModel` can be created with the `php bones make:ormmodel --type=resource` [console command](README.md).

Configuration includes:

- [primary_key](#primary_key)
- [cursor_field](#cursor_field)
- [related_fields](#related_fields)
- [required_fields](#required_fields)
- [allowed_fields_write](#allowed_fields_write)
- [binary_fields](#binary_fields)
- [unique_fields](#unique_fields)
- [allowed_fields_read](#allowed_fields_read)
- [search_fields](#search_fields)
- [max_related_depth](#max_related_depth)
- [default_limit](#default_limit)
- [max_limit](#max_limit)
- [max_aggregates](#max_aggregates)

Methods include:

- [getScope](#getscope)
- [onCreating](#oncreating)
- [onCreated](#oncreated)
- [onReading](#onreading)
- [onRead](#onread)
- [onUpdating](#onupdating)
- [onUpdated](#onupdated)
- [onWriting](#onwriting)
- [onWritten](#onwritten)
- [onDeleting](#ondeleting)
- [onDeleted](#ondeleted)
- [onBegin](#onbegin)
- [onComplete](#oncomplete)
- [createRelatedModel](#createrelatedmodel)
- [getPrimaryKey](#getprimarykey)
- [getCursorField](#getcursorfield)
- [getRelatedFields](#getrelatedfields)
- [getRequiredFields](#getrequiredfields)
- [getAllowedFieldsWrite](#getallowedfieldswrite)
- [getBinaryFields](#getbinaryfields)
- [getAllowedFieldsRead](#getallowedfieldsread)
- [getSearchFields](#getsearchfields)
- [getMaxRelatedDepth](#getmaxrelateddepth)
- [getDefaultLimit](#getdefaultlimit)
- [getMaxLimit](#getmaxlimit)
- [getMaxAggregates](#getmaxaggregates)
- [getRelatedModel](#getrelatedmodel)
- [getSoftDeleteField](#getsoftdeletefield)
- [getJoinConditions](#getjoinconditions)
- [getCount](#getcount)
- [exists](#exists)
- [create](#create)
- [list](#list)
- [read](#read)
- [find](#find)
- [replicate](#replicate)
- [update](#update)
- [upsert](#upsert)
- [delete](#delete)

## primary_key

Primary key field. This field must be [readable](#allowed_fields_read).

- Visibility: `protected`
- Type: `string`

## cursor_field

Unique, sequential field to use for cursor-based pagination. This field must be [readable](#allowed_fields_read).

- Visibility: `protected`
- Type: `string`

## related_fields

Related field definitions as `column => ResourceModel::class`.

This associates the column in the model's table with the primary key of the related `ResourceModel`.

When related fields are returned or used to filter or sort with the [list](#list) method,
related resources outside the related model's [scope](#getscope), or which are soft-deleted, are never included.
Instead, the fields of the related resource will be `null`.

**NOTE:** The [onReading](#onreading) method of a related model is not applied to related fields.
Use [getScope](#getscope) to restrict which related resources can be returned.

- Visibility: `protected`
- Type: `array`

**Example:**

```php
 protected array $related_fields = [
    'user' => Users::class,
];
```

## required_fields

Fields which are required when creating resource.

- Visibility: `protected`
- Type: `array`

## allowed_fields_write

Rules for any fields which can be written to the resource.
If a field is required, use `$required_fields` instead.

See [Validator](https://github.com/bayfrontmedia/php-validator/blob/master/docs/validator.md) library.

- Visibility: `protected`
- Type: `array`

**Example:**

```php
protected array $allowed_fields_write = [
    'name' => 'isString|lengthLessThan:255',
    'description' => 'isString|lengthLessThan:255',
];
```

## binary_fields

Fields which are stored as binary UUID.
These fields will be converted from UUID to binary when writing, and from binary to UUID when reading.

Binary fields are excluded from search queries as they cannot be searched using `LIKE`.

- Visibility: `protected`
- Type: `array`

**Example:**

```php
protected array $binary_fields = [
    'id',
    'tenant_id'
];
```

## unique_fields

Unique fields whose values are checked on create/update.
The database is queried once for each key.

This check provides a helpful exception message, but unique indexes in the database
are what guarantee uniqueness. An `AlreadyExistsException` is also thrown if the database
rejects a duplicate value.

Uniqueness of a single field as a string, or across multiple fields as an array.

**NOTE:** `null` values are always allowed.

- Visibility: `protected`
- Type: `array`

**Example:**

```php
protected array $unique_fields = [
    'email', // "email" must be unique
    [ // "name" and "tenant" combination must be unique
        'name',
        'tenant'
    ],
];
```

## allowed_fields_read

Fields which can be read from the resource.

- Visibility: `protected`
- Type: `array`

## search_fields

Fields which are searched. These fields must be [readable](#allowed_fields_read).
For best performance, all searchable fields should be indexed.

When empty, the resource cannot be searched, and an `InvalidRequestException` is thrown
when a search string is used with the [list](#list) method.

- Visibility: `protected`
- Type: `array`

## max_related_depth

Maximum related field depth allowed to query.
If set, this value overrides the ORM service [config value](../setup.md#configuration).

- Visibility: `protected`
- Type: `int`

## default_limit

Default query limit when none is specified.
If set, this value overrides the ORM service [config value](../setup.md#configuration).

- Visibility: `protected`
- Type: `int`

## max_limit

Maximum limit allowed to query, or `-1` for unlimited.
If set, this value overrides the ORM service [config value](../setup.md#configuration).

- Visibility: `protected`
- Type: `int`

## max_aggregates

Maximum number of aggregate functions allowed to query with the [OrmCollection getAggregate](../ormcollection.md#getaggregate) method.
If set, this value overrides the ORM service [config value](../setup.md#configuration).

- Visibility: `protected`
- Type: `int`

## getScope

**Description:**

Get conditions which scope the resources of this model, such as to a tenant, as `column => value`.

A `null` value checks for `NULL`, an array value checks for any of its values, and any other value checks for equality.
Values are always bound as parameters.

The scope is applied to every query which reads this model's resources, including when this model is
joined as a related model by the [list](#list) method. Unlike [onReading](#onreading), the scope
therefore protects related resources.

**Example:**

```php
public function getScope(): array
{
    return [
        'tenant_id' => $this->tenant_id
    ];
}
```

**Parameters:**

- (none)

**Returns:**

- (array)

## onCreating

**Description:**

Filter fields before creating resource.

**Parameters:**

- `$fields` (array)

**Returns:**

- (array)

## onCreated

**Description:**

Actions to perform after a resource is created.

**Parameters:**

- `$resource` [OrmResource](../ormresource.md)

**Returns:**

- (void)

## onReading

**Description:**

Filter query before reading resource(s).

**NOTE:** This method is not applied when this model is joined as a related model by the [list](#list) method.
Use [getScope](#getscope) for conditions which must always apply, such as restricting resources to a tenant.

**Parameters:**

- `$query` [Query](https://github.com/bayfrontmedia/simple-pdo/blob/master/docs/query-builder.md)

**Returns:**

- [Query](https://github.com/bayfrontmedia/simple-pdo/blob/master/docs/query-builder.md)

## onRead

**Description:**

Filter fields after a resource is read.

**Parameters:**

- `$fields` (array)

**Returns:**

- (array)

## onUpdating

**Description:**

Filter fields before updating resource.

**Parameters:**

- `$existing` [OrmResource](../ormresource.md)
- `$fields` (array): Fields to update

**Returns:**

- (array)

## onUpdated

**Description:**

Actions to perform after a resource is updated.

**Parameters:**

- `$resource` [OrmResource](../ormresource.md): Newly updated resource
- `$previous` [OrmResource](../ormresource.md): Previously existing resource
- `$fields` (array): Updated fields

**Returns:**

- (void)

## onWriting

**Description:**

Filter fields before writing to resource (creating and updating).

**Parameters:**

- `$fields` (array)

**Returns:**

- (array)

## onWritten

**Description:**

Actions to perform after a resource is written (created and updated).

**Parameters:**

- `$resource` [OrmResource](../ormresource.md)

**Returns:**

- (void)

## onDeleting

**Description:**

Actions to perform before a resource is deleted.

**Parameters:**

- `$resource` [OrmResource](../ormresource.md)

**Returns:**

- (void)

## onDeleted

**Description:**

Actions to perform after a resource is deleted.

**Parameters:**

- `$resource` [OrmResource](../ormresource.md)

**Returns:**

- (void)

## onBegin

**Description:**

Called before any actionable `ResourceModel` method is executed.
Functions executed inside another are ignored.
The name of the function is passed as a parameter.

**Parameters:**

- `$function` (string): Function which began

**Returns:**

- (void)

## onComplete

**Description:**

Called after any actionable ResourceModel method is successfully executed.
Functions executed inside another are ignored.
The name of the function is passed as a parameter.

This method is not called if the function throws an exception.

**Parameters:**

- `$function` (string): Function which completed

**Returns:**

- (void)

## createRelatedModel

**Description:**

Create related model instance.

By default, related models are created using the Bones service container.
This method can be overridden to create related models differently.

- Visibility: `protected`

**Parameters:**

- `$namespaced_class` (string)

**Returns:**

- [ResourceModel](resourcemodel.md)

## getPrimaryKey

**Description:**

Get primary key field name.

**Parameters:**

- (none)

**Returns:**

- (string)

## getCursorField

**Description:**

Get cursor field name.

**Parameters:**

- (none)

**Returns:**

- (string)

## getRelatedFields

**Description:**

Get related field definitions as `column => ResourceModel::class`.

**Parameters:**

- (none)

**Returns:**

- (array)

## getRequiredFields

**Description:**

Get fields which are required when creating resource.

**Parameters:**

- (none)

**Returns:**

- (array)

## getAllowedFieldsWrite

**Description:**

Get rules for any fields which can be written to the resource.

**Parameters:**

- (none)

**Returns:**

- (array)

## getBinaryFields

**Description:**

Get fields which are stored as binary UUID.

**Parameters:**

- (none)

**Returns:**

- (array)

## getAllowedFieldsRead

**Description:**

Get fields which can be read from the resource.

**Parameters:**

- (none)

**Returns:**

- (array)

## getSearchFields

**Description:**

Get fields which are searched.

**Parameters:**

- (none)

**Returns:**

- (array)

## getMaxRelatedDepth

**Description:**

Get maximum related field depth allowed to query.

**Parameters:**

- (none)

**Returns:**

- (int)

## getDefaultLimit

**Description:**

Get default query limit.

**Parameters:**

- (none)

**Returns:**

- (int)

## getMaxLimit

**Description:**

Get maximum limit allowed to query, or `-1` for unlimited.

**Parameters:**

- (none)

**Returns:**

- (int)

## getMaxAggregates

**Description:**

Get maximum number of aggregate functions allowed to query.

**Parameters:**

- (none)

**Returns:**

- (int)

## getRelatedModel

**Description:**

Get related model instance for a related field.

Related model instances are cached.

**Parameters:**

- `$column` (string): Related field

**Returns:**

- [ResourceModel](resourcemodel.md)

**Throws:**

- `Bayfront\BonesService\Orm\Exceptions\UnexpectedException`

## getSoftDeleteField

**Description:**

Get the field used to save the soft-deleted date, or `null` if the model does not use the [SoftDeletes](../traits/softdeletes.md) trait.

**Parameters:**

- (none)

**Returns:**

- (string|null)

## getJoinConditions

**Description:**

Get conditions used when this model is joined as a related model, including its [scope](#getscope) and excluding soft-deleted resources.

**Parameters:**

- `$alias` (string): Alias of the joined table

**Returns:**

- (array): Conditions as `column => value`

## getCount

**Description:**

Get total number of resources.

Query is filtered through the [onReading](#onreading) method.

**Parameters:**

- (none)

**Returns:**

- (int)

**Throws:**

- `Bayfront\BonesService\Orm\Exceptions\UnexpectedException`

## exists

**Description:**

Does resource exist?

Query is filtered through the [onReading](#onreading) method.

**Parameters:**

- `$primary_key_id` (mixed)

**Returns:**

- (bool)

**Throws:**

- `Bayfront\BonesService\Orm\Exceptions\UnexpectedException`

## create

**Description:**

Create new resource.

**Parameters:**

- `$fields` (array)

**Returns:**

- [OrmResource](../ormresource.md)

**Throws:**

- `Bayfront\BonesService\Orm\Exceptions\AlreadyExistsException`
- `Bayfront\BonesService\Orm\Exceptions\DoesNotExistException`
- `Bayfront\BonesService\Orm\Exceptions\InvalidFieldException`
- `Bayfront\BonesService\Orm\Exceptions\UnexpectedException`

## list

**Description:**

List resources.

**Parameters:**

- [QueryParserInterface](../utilities/queryparserinterface.md)
- `$list_all = false` (bool): Override any limits to list all existing

**Returns:**

- [OrmCollection](../ormcollection.md)

**Throws:**

- `Bayfront\BonesService\Orm\Exceptions\InvalidRequestException`
- `Bayfront\BonesService\Orm\Exceptions\UnexpectedException`

## read

**Description:**

Get entire resource.

A [FieldParserInterface](../utilities/fieldparserinterface.md) can be used to identify requested fields.

**Parameters:**

- `$primary_key_id` (mixed)
- `$fields = []` (array): Fields to read, or empty for all readable

**Returns:**

- (array)

**Throws:**

- `Bayfront\BonesService\Orm\Exceptions\DoesNotExistException`
- `Bayfront\BonesService\Orm\Exceptions\InvalidRequestException`
- `Bayfront\BonesService\Orm\Exceptions\UnexpectedException`

## find

**Description:**

Return `OrmResource` instance for a single resource.

**Parameters:**

- `$primary_key_id` (mixed)

**Returns:**

- [OrmResource](../ormresource.md)

**Throws:**

- `Bayfront\BonesService\Orm\Exceptions\DoesNotExistException`
- `Bayfront\BonesService\Orm\Exceptions\UnexpectedException`

## replicate

**Description:**

Replicate existing resource.

**Parameters:**

- `$primary_key_id` (mixed): Resource to replicate
- `$fields = []` (array): Overwrite existing field values

**Returns:**

- [OrmResource](../ormresource.md)

**Throws:**

- `Bayfront\BonesService\Orm\Exceptions\AlreadyExistsException`
- `Bayfront\BonesService\Orm\Exceptions\DoesNotExistException`
- `Bayfront\BonesService\Orm\Exceptions\InvalidFieldException`
- `Bayfront\BonesService\Orm\Exceptions\UnexpectedException`

## update

**Description:**

Update existing resource.

**Parameters:**

- `$primary_key_id` (mixed)
- `$fields` (array)

**Returns:**

- [OrmResource](../ormresource.md)

**Throws:**

- `Bayfront\BonesService\Orm\Exceptions\AlreadyExistsException`
- `Bayfront\BonesService\Orm\Exceptions\DoesNotExistException`
- `Bayfront\BonesService\Orm\Exceptions\InvalidFieldException`
- `Bayfront\BonesService\Orm\Exceptions\UnexpectedException`

## upsert

**Description:**

Upsert resource.

This will create a new resource, or update a resource if one with matching unique field values already exist.
A `DoesNotExistException` will be thrown, and nothing is written, if the existing resource cannot be read.
For example, when it is outside the model's [scope](#getscope) or [onReading](#onreading) conditions,
or is soft-deleted and the methods [withTrashed](../traits/softdeletes.md#withtrashed) or [onlyTrashed](../traits/softdeletes.md#onlytrashed) are not used.

**NOTE:** The primary key and [unique fields](#unique_fields) are used to find the existing resource,
so all unique keys of the table must be defined as unique fields.

**Parameters:**

- `$fields` (array)

**Returns:**

- [OrmResource](../ormresource.md)

**Throws:**

- `Bayfront\BonesService\Orm\Exceptions\DoesNotExistException`
- `Bayfront\BonesService\Orm\Exceptions\InvalidFieldException`
- `Bayfront\BonesService\Orm\Exceptions\UnexpectedException`

## delete

**Description:**

Delete single resource.

To permanently delete a soft-deleted resource, use the [hardDelete](../traits/softdeletes.md#harddelete) method instead.

**Parameters:**

- `$primary_key_id` (mixed)

**Returns:**

- (bool)

**Throws:**

- `Bayfront\BonesService\Orm\Exceptions\UnexpectedException`