<?php

namespace OpenSoutheners\LaravelScim;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Eloquent\Castable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use OpenSoutheners\LaravelScim\Attributes\ScimSchemaAttribute;
use OpenSoutheners\LaravelScim\Enums\ScimBadRequestErrorType;
use OpenSoutheners\LaravelScim\Exceptions\ScimErrorException;
use OpenSoutheners\LaravelScim\Support\SCIM;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Symfony\Component\TypeInfo\Type;

/**
 * @template TModel of Model = Model
 */
abstract readonly class ScimSchema implements Arrayable
{
    public ?string $id;

    public ?string $externalId;

    public ?SchemaMeta $meta;

    /** @var array<string, true> */
    private array $requestAttributes;

    abstract public static function getSchemaName(): string;

    abstract public static function getSchemaDescription(): string;

    abstract public static function getSchemaUrns(): array;

    abstract public static function query(Builder $query): void;

    /**
     * Get the database column name for the SCIM externalId attribute.
     */
    public static function getExternalIdColumn(): string
    {
        return config('scim.external_id_column', 'external_id');
    }

    /**
     * Create a schema instance with type coercion from an associative or positional array.
     *
     * @param  array  $args  Named or positional arguments
     */
    public static function create(array $args): static
    {
        $metadata = SchemaMetadataCache::for(static::class);
        $coerced = [];

        foreach ($metadata->parameters as $paramMeta) {
            if (array_key_exists($paramMeta->name, $args)) {
                $value = $args[$paramMeta->name];
            } elseif (array_key_exists($paramMeta->position, $args)) {
                $value = $args[$paramMeta->position];
            } elseif ($paramMeta->hasDefault) {
                continue;
            } else {
                $value = null;
            }

            $coerced[$paramMeta->name] = self::coerceCollection($paramMeta->parentType, $value);
        }

        $schemaClass = static::class;

        return new $schemaClass(...$coerced);
    }

    /**
     * @deprecated Use promoted properties with create() instead.
     */
    protected function fill(...$argValues): void
    {
        // Handle being called with a single array (e.g., $this->fill(func_get_args()))
        if (count($argValues) === 1 && is_array($argValues[0])) {
            $argValues = $argValues[0];
        }

        $metadata = SchemaMetadataCache::for(static::class);

        // Skip if properties already initialized (promoted properties or create() path)
        $firstParam = $metadata->parameters[array_key_first($metadata->parameters)] ?? null;
        if ($firstParam && property_exists($this, $firstParam->name)) {
            try {
                $this->{$firstParam->name};
                return; // Already initialized
            } catch (\Error) {
                // Not initialized — proceed with fill
            }
        }

        foreach ($metadata->parameters as $paramMeta) {
            $value = $argValues[$paramMeta->position] ?? null;

            $this->{$paramMeta->name} = self::coerceCollection($paramMeta->parentType, $value);
        }
    }

    private static function collectionType(?Type $type): ?Type\CollectionType
    {
        if ($type instanceof Type\NullableType) {
            $type = $type->getWrappedType();
        }

        return $type instanceof Type\CollectionType ? $type : null;
    }

    private static function coerceCollection(?Type $type, mixed $value): mixed
    {
        $collectionType = self::collectionType($type);

        if (! $collectionType || ! is_array($value)) {
            return $value;
        }

        $itemType = $collectionType->getCollectionValueType();
        $class = (string) $itemType;

        if (! class_exists($class)) {
            return $value;
        }

        $parameters = (new ReflectionClass($class))->getConstructor()?->getParameters() ?? [];

        return array_map(function ($item) use ($class, $parameters) {
            if (! is_array($item)) {
                return $item;
            }

            $known = array_change_key_case($item);
            if (array_key_exists('$ref', $known)) {
                $known['ref'] ??= $known['$ref'];
            }

            $arguments = [];
            foreach ($parameters as $parameter) {
                $name = $parameter->getName();
                $key = strtolower($name);
                $position = $parameter->getPosition();

                if (array_key_exists($key, $known)) {
                    $argument = $known[$key];
                } elseif (array_key_exists($position, $known)) {
                    $argument = $known[$position];
                } else {
                    continue;
                }

                $parameterType = $parameter->getType();
                $arguments[$name] = $parameterType instanceof ReflectionNamedType && $parameterType->getName() === 'bool'
                    ? SCIM::normalizeBoolean($argument)
                    : $argument;
            }

            try {
                return new $class(...$arguments);
            } catch (\TypeError $exception) {
                throw new ScimErrorException(ScimBadRequestErrorType::InvalidValue, previous: $exception);
            }
        }, $value);
    }

    /**
     * Create a schema instance from an Eloquent model.
     *
     * @param  TModel  $model
     */
    public static function fromModel(Model $model): static
    {
        $metadata = SchemaMetadataCache::for(static::class);

        $args = [];

        foreach ($metadata->parameters as $paramMeta) {
            if ($paramMeta->isRelationship) {
                $scimAttr = $paramMeta->scimAttribute;
                $relationName = $scimAttr->modelRelationship;
                $model->loadMissing($relationName);
                $related = $model->getRelation($relationName);

                if ($related instanceof \Illuminate\Database\Eloquent\Collection) {
                    $valueKey = $scimAttr->relationshipValueKey ?? $model->$relationName()->getRelated()->getKeyName();

                    $args[] = $related->map(function ($item) use ($valueKey) {
                        return [
                            'value' => (string) $item->getAttribute($valueKey),
                            'display' => $item->getAttribute('name') ?? $item->getAttribute('display_name'),
                        ];
                    })->all();
                } else {
                    $args[] = $related;
                }
            } else {
                $modelAttribute = $paramMeta->scimAttribute?->modelAttribute ?? $paramMeta->name;
                $value = $model->getAttribute($modelAttribute);
                if (self::collectionType($paramMeta->parentType)) {
                    $value = match (true) {
                        $value instanceof Arrayable => $value->toArray(),
                        is_object($value) => (array) $value,
                        is_scalar($value) => null,
                        default => $value,
                    };
                }

                $args[] = $value;
            }
        }

        $instance = static::create($args);

        $instance->setBaseProperties($model);

        return $instance;
    }

    /**
     * Set base SCIM properties (id, externalId, meta) from a model.
     */
    protected function setBaseProperties(Model $model): void
    {
        $this->id = (string) $model->getKey();
        $this->externalId = $model->getAttribute(static::getExternalIdColumn());
        $created = $model->getAttribute($model->getCreatedAtColumn());
        $updated = $model->getAttribute($model->getUpdatedAtColumn());
        $this->meta = new SchemaMeta(
            url: route('scim.v2.SchemaActions.show', ['schema' => SCIM::resourceSegment(static::class), 'id' => $this->id]),
            created: $created === null ? null : CarbonImmutable::parse($created),
            lastModified: $updated === null ? null : CarbonImmutable::parse($updated),
            resourceType: static::getSchemaName(),
        );
    }

    /**
     * Convert the schema to an unsaved Eloquent model, reusing the supplied instance.
     *
     * @param  TModel|null  $model
     * @return TModel
     */
    public function toModel(?Model $model = null): Model
    {
        if (! $model) {
            $repository = app(Repository::class);
            /** @var class-string<TModel>|null $modelClass */
            $modelClass = $repository->getModelForSchema(static::class);

            if (! $modelClass) {
                throw new \RuntimeException('No model registered for schema ' . static::class);
            }

            $model = new $modelClass;
        }

        return $this->applyToModel($model);
    }

    /**
     * Record the validated attributes supplied by a SCIM write request.
     *
     * @internal
     */
    public function setRequestAttributes(array $attributes): void
    {
        $this->requestAttributes = array_fill_keys(array_keys($attributes), true);

        if (array_key_exists('externalId', $attributes) && ! (new ReflectionProperty(self::class, 'externalId'))->isInitialized($this)) {
            $this->externalId = $attributes['externalId'];
        }
    }

    /**
     * Apply schema attribute values to an existing model (unsaved).
     * For SCIM requests, the default mapper applies only supplied attributes.
     *
     * @param  TModel  $model
     * @return TModel
     */
    public function applyToModel(Model $model): Model
    {
        $metadata = SchemaMetadataCache::for(static::class);
        $columns = null;

        foreach ($metadata->writableParams as $paramMeta) {
            $name = $paramMeta->name;

            if (! $this->shouldApplyAttribute($name)) {
                continue;
            }

            $value = $this->{$name};
            $modelAttribute = $paramMeta->scimAttribute?->modelAttribute ?? $name;
            $hasMutator = $model->hasSetMutator($modelAttribute) || $model->hasAttributeSetMutator($modelAttribute);
            $cast = $model->getCasts()[$modelAttribute] ?? '';
            $castClass = explode(':', $cast, 2)[0];
            $jsonCast = in_array($cast, ['array', 'json', 'object', 'collection', 'encrypted:array', 'encrypted:json', 'encrypted:object', 'encrypted:collection'], true);
            $customCast = is_a($castClass, Castable::class, true)
                || is_a($castClass, CastsAttributes::class, true) || is_a($castClass, CastsInboundAttributes::class, true);
            $complex = $paramMeta->scimAttribute?->multiValued || self::collectionType($paramMeta->parentType)
                || is_array($value) || is_object($value);

            if ($complex && ! $hasMutator && ! $jsonCast && ! $customCast) {
                continue;
            }

            if (! $hasMutator && ! $customCast && ! self::hasColumn($model, $modelAttribute, $columns)) {
                continue;
            }

            if ($jsonCast && ! $hasMutator) {
                if ($value instanceof Arrayable) {
                    $value = $value->toArray();
                } elseif (is_array($value)) {
                    $value = array_map(fn ($item) => $item instanceof Arrayable ? $item->toArray() : $item, $value);
                }
            }

            $model->setAttribute($modelAttribute, $value);
        }

        if ($this->shouldApplyAttribute('externalId')) {
            $column = static::getExternalIdColumn();
            if ($model->hasSetMutator($column) || $model->hasAttributeSetMutator($column)
                || self::hasColumn($model, $column, $columns)) {
                $model->setAttribute($column, $this->externalId);
            }
        }

        return $model;
    }

    private static function hasColumn(Model $model, string $attribute, ?array &$columns): bool
    {
        if (array_key_exists($attribute, $model->getAttributes())) {
            return true;
        }

        $columns ??= $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());

        return in_array($attribute, $columns, true);
    }

    protected function shouldApplyAttribute(string $name): bool
    {
        if (! isset($this->requestAttributes)) {
            return isset($this->{$name});
        }

        return isset($this->requestAttributes[$name])
            && property_exists($this, $name)
            && (new ReflectionProperty($this, $name))->isInitialized($this);
    }

    /**
     * Sync relationship attributes after model save.
     */
    public function syncRelationships(Model $model): void
    {
        $metadata = SchemaMetadataCache::for(static::class);

        foreach ($metadata->relationshipParams as $paramMeta) {
            $paramName = $paramMeta->name;

            if (! $this->shouldApplyAttribute($paramName)) {
                continue;
            }

            // Check if property is initialized (readonly properties may not be)
            try {
                $value = $this->{$paramName};
            } catch (\Error) {
                continue;
            }

            if ($value === null) {
                continue;
            }

            $scimAttr = $paramMeta->scimAttribute;
            $relationName = $scimAttr->modelRelationship;
            $relation = $model->$relationName();

            if ($relation instanceof BelongsToMany) {
                $valueKey = $scimAttr->relationshipValueKey ?? $relation->getRelated()->getKeyName();

                $ids = collect($value)->map(function ($item) use ($valueKey) {
                    if ($item instanceof Arrayable) {
                        $arr = $item->toArray();
                        return $arr['value'] ?? $arr[$valueKey] ?? null;
                    }

                    if (is_array($item)) {
                        return $item['value'] ?? $item[$valueKey] ?? null;
                    }

                    return $item;
                })->filter(fn ($id) => $id !== null && $id !== '')->values()->all();

                $relation->sync($ids);
            }
        }
    }

    /**
     * Get the instance as an array.
     *
     * @return array<string, mixed>
     */
    public function toArray()
    {
        $result = [];
        $metadata = SchemaMetadataCache::for(static::class);

        foreach ($metadata->properties as $property) {
            if (!$property->isInitialized($this)) {
                continue;
            }

            $propertyValue = $property->getValue($this);

            if ($property->getName() === 'externalId' && $propertyValue === null) {
                continue;
            }

            if ($propertyValue instanceof CarbonInterface) {
                $propertyValue = $propertyValue->toIso8601String();
            }

            if ($propertyValue instanceof Arrayable) {
                $propertyValue = $propertyValue->toArray();
            }

            if (is_array($propertyValue) && isset($propertyValue[0]) && $propertyValue[0] instanceof Arrayable) {
                /** @var Arrayable $item */
                $propertyValue = array_map(fn ($item) => $item->toArray(), $propertyValue);
            }

            // Check for extension URN — group under namespace key
            $attrs = $property->getAttributes(ScimSchemaAttribute::class);
            $scimAttr = $attrs ? $attrs[0]->newInstance() : null;

            if ($scimAttr?->extensionUrn) {
                $result[$scimAttr->extensionUrn][$property->getName()] = $propertyValue;
            } else {
                $result[$property->getName()] = $propertyValue;
            }
        }

        $result['schemas'] = static::getSchemaUrns();

        return $result;
    }
}
