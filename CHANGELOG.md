# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.4.0] - 2026-12-03

### Security

- Resolve SCIM show, update, and delete actions through the schema's query scope. Scope custom route bindings and pass the resolved model to the view gate.
- Group client list filters so an OR filter cannot escape the schema's scope.

### Changed

- Persist only validated attributes supplied by the request. Complex attributes require a cast, setter, or relationship mapping. Save the model and sync relationships in one transaction.
- Allow the deleting event listener to cancel model deletion while the SCIM route still returns 204.
- Return canonical resource metadata and location headers. Resource type endpoints are relative to the SCIM base URL.

### Added

- Support individual resource-type discovery, attribute projection, and POST search for registered resources.

### Fixed

- Honor SCIM pagination offsets and count-only queries.
- Report SCIM errors for duplicate values, stale write preconditions, malformed collection entries, and unmatched filtered replacements.
- Remove only the listed group members when Entra sends a PATCH remove with a value.
- Accept pathless PATCH attribute maps, string booleans, and case-insensitive attribute paths. Return SCIM errors for unsupported PATCH filters and unexpected exceptions.
- Ignore extra value-object keys and supply defaults for optional user role fields.

## [0.2.0] - 2026-12-02

### Added

- `SchemaMetadataCache`, `SchemaMetadata`, `ParameterMetadata` — static singleton cache for all reflection-derived schema data, eliminating per-request reflection overhead
- `ScimSchema::create(array $args)` factory method with type coercion, replacing the `fill(func_get_args())` pattern
- `SchemaQueryResolver` — extracted query management and `Responsable` implementation from `SchemaMapper`
- `SchemaRequestValidator` — extracted validation and schema instantiation from `SchemaMapper`
- `SchemaPatchOperator` — extracted PATCH operation logic from `SchemaMapper`
- `ScimSchema::getExternalIdColumn()` — configurable database column for SCIM externalId (defaults to `config('scim.external_id_column', 'external_id')`)
- `Repository::getByRouteSlug()` — case-insensitive route slug resolution with backward-compatible fallback
- `extensionUrn` property on `ScimSchemaAttribute` — enables SCIM extension namespace grouping in JSON output
- `EnterpriseUserScimSchema::EXTENSION_URN` constant
- Extension namespace flattening in `SchemaRequestValidator::fromRequest()` for incoming requests
- Config key `scim.external_id_column` for customizing the externalId database column
- Telegram announcements for stable releases, with release notes, Composer instructions, and an Open Southeners banner

### Changed

- Schema PHPDoc templates associate a schema with its Eloquent model type. The upgrade guide documents the native mapper signatures in the published `0.1.x` releases.
- CI tests Laravel 12 and 13 on PHP 8.5 and Laravel 13 on PHP 8.6.
- `ScimSchema::fill()` now has early-return check for already-initialized properties (safe with promoted properties)
- `ScimSchema::fromModel()` uses `create()` factory instead of direct constructor call
- `SchemaMapper::fromRequest()` uses `create()` factory instead of direct constructor call
- `SchemaMapper` is now a thin deprecated facade delegating to the 3 extracted classes
- `Repository::add()` auto-registers route slugs for faster resolution
- `ServiceProvider`, `ListModelsForScim`, `GetModelForScim` use `getByRouteSlug()` instead of `getBySuffix(Str::singular())`
- `GetModelScimAttributesMap` now delegates to `SchemaMetadataCache` instead of using fresh reflection
- `ScimSchema::toArray()` groups attributes with `extensionUrn` under their namespace key

### Deprecated

- `ScimSchema::fill()` — use promoted properties with `create()` instead (old pattern still works)
- `SchemaMapper` — use `SchemaQueryResolver`, `SchemaRequestValidator`, `SchemaPatchOperator` directly

## [0.1.1] - 2026-03-19

### Added

- CRUD persistence for User and Group resources (create, update, delete now save to database)
- `fromModel()`, `toModel()`, `applyToModel()`, `syncRelationships()` on `ScimSchema`
- `GroupMember` value object for SCIM Group member attributes
- `members` property on `GroupScimSchema`
- `relationshipValueKey` on `ScimSchemaAttribute` for relationship mapping
- `Repository::getModelForSchema()` for schema-to-model resolution
- PATCH remove with filter path support (e.g., `members[value eq "123"]`)
- Automatic SCIM-compliant error formatting for all SCIM routes (registered in ServiceProvider)
- `ValidationException` rendered as SCIM 400 with `scimType: "invalidValue"`

### Changed

- `ScimErrorException` now emits RFC 7644 compliant responses (`schemas`, `status`, `scimType`, `detail`) instead of non-standard `errors` object
- ServiceProviderConfig `filter.supported` set to `true` (filtering is implemented)
- ServiceProviderConfig `changePassword.supported` set to `false` (not implemented)
- ServiceProviderConfig `filter.maxResults` default changed from 10 to 100
- Gate authorization moved before input parsing in `CreateScimModel` and `UpdateScimModel`

### Fixed

- `fill()` now handles `func_get_args()` array wrapping correctly
- `addValueToPath` now merges list items and writes back with `replace: true` (PATCH add for members was silently lost)
- PATCH remove on array attributes sets `[]` instead of `unset` so relationship sync clears correctly
- `toArray()` now serializes `Arrayable` value objects (was commented out)

### Removed

- `errors` constructor parameter on `ScimErrorException` (replaced by `detail` string)

## [0.1.0] - 2026-03-19

### Added

- Initial release!
