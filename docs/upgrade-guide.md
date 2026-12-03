# Upgrade Guide

## From 0.2.0 to 0.4.0

### Response metadata and discovery

Use `meta.location` in JSON responses. The PHP `SchemaMeta::$url` property still supplies this value. Resource type endpoints such as `/Users` are relative to your SCIM base URL. Clients can request an exact page with `startIndex` and `count`, or request the total with `count=0`.

### Single-resource scoping and authorization

Show, update, and delete now resolve the model within the schema's `query()` scope using its Eloquent primary key. A resource outside that scope returns 404. The `scim.{table}.view` gate receives the resolved model, so update any view gate that expects an ID. If you use an alternate route identifier, implement `resolveScimRouteBinding()` to resolve it. The package checks the returned model's key against the scope before using it.

### Model writes

The default `applyToModel(Model $model): Model` applies only validated attributes supplied by the request. PATCH uses the affected operation paths. POST and PUT use the fields in the request body. Omitted values leave existing values and model defaults intact. Relationship synchronization follows the same selection.

Use an Eloquent JSON or custom cast, a setter, or a SCIM relationship mapping for complex and multi-valued attributes. An attribute mapped to a scalar column through `modelAttribute` alone skips complex values. Override `applyToModel()` to control which fields SCIM may write, for example when it operates on a tenant membership tied to a shared global record. Overrides can use `shouldApplyAttribute($name)` to check whether the request supplied an attribute. Override `syncRelationships()` separately when the relationship write also needs custom handling.

### Tenant-aware deletion

The `scim.model.deleting: {model class}` event is haltable. A listener can detach the tenant membership and return `false` to skip model deletion. The API still returns 204, and `scim.model.deleted` fires only when the model is deleted. See [Events](events.md#delete-resource-delete).

## From 0.1.x to 0.2.0

### Custom model mapping overrides

Both published `0.1.x` releases declare `fromModel()` and `toModel()` on `ScimSchema`. If your schema already defined either method, use a compatible signature when upgrading from a build without those declarations.

```php
use Illuminate\Database\Eloquent\Model;

public static function fromModel(Model $model): static
public function toModel(?Model $model = null): Model
```

In `fromModel()`, accept any Eloquent `Model` at the signature level, check the concrete type inside the method if needed, and return a late-bound instance such as `new static(...)`. For `toModel()`, retain the optional argument and use it when supplied. You may declare a concrete Eloquent subtype such as `User` as the return type.

In `0.2.0`, add `@extends UserScimSchema<User>` (using your imported user model and base schema) to identify the associated model for static analysis. See [Defining Schemas](defining-schemas.md#typing-custom-model-mapping) for an example.

### What changed

1. **Schema metadata is now cached** - Reflection and Symfony PropertyInfo are no longer created on every request. This is automatic and requires no code changes.

2. **`SchemaMapper` is deprecated** - It has been split into three focused classes:
   - `SchemaQueryResolver` - query management and response generation
   - `SchemaRequestValidator` - request validation and schema instantiation
   - `SchemaPatchOperator` - PATCH operation logic

   If you injected `SchemaMapper` directly, it still works as a thin wrapper. No action needed.

3. **`fill()` is deprecated** - A new `ScimSchema::create(array $args)` factory handles type coercion. The internal code now uses `create()`, but `fill()` still works in your constructors.

4. **Route resolution improved** - Routes are now resolved via case-insensitive slug matching instead of `Str::singular()`. Both `/scim/v2/Users` and `/scim/v2/users` work.

5. **`externalId` column is configurable** - Set `scim.external_id_column` in config or override `getExternalIdColumn()` per schema.

6. **Enterprise extension namespacing** - Attributes with `extensionUrn` are now properly grouped under their URN key in JSON output.

### New config keys

Add these to your `config/scim.php` if you published the config previously:

```php
'external_id_column' => 'external_id',
```

Or re-publish the config:

```bash
php artisan vendor:publish --tag=laravel-scim --force
```

### Optional migration: promoted properties

Your schema constructors can optionally be simplified. This is **not required** - the old pattern works indefinitely.

```php
// Before (still works)
public function __construct(
    #[ScimSchemaAttribute(modelAttribute: 'email')]
    string $userName,
) {
    $this->fill(func_get_args());
}

// After (optional, removes fill dependency)
// Note: promoted property types must match parent class types
public function __construct(
    #[ScimSchemaAttribute(modelAttribute: 'email')]
    public ?string $userName = null,
) {}
```

{% hint style="warning" %}
When using promoted properties, the type must match the parent class property declaration. If the parent declares `public ?string $userName`, the child must also use `?string`, not `string`.
{% endhint %}
