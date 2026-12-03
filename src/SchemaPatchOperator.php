<?php

namespace OpenSoutheners\LaravelScim;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use OpenSoutheners\LaravelScim\Enums\ScimBadRequestErrorType;
use OpenSoutheners\LaravelScim\Enums\ScimPatchOp;
use OpenSoutheners\LaravelScim\Exceptions\ScimErrorException;
use OpenSoutheners\LaravelScim\Support\SCIM;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\NullableType;

class SchemaPatchOperator
{
    /** @var array<string, true> */
    private array $changedAttributes = [];

    /**
     * @param  class-string<ScimSchema>  $schema
     */
    public function __construct(
        protected string $schema,
        protected Builder|Model|null $query = null,
    ) {
    }

    /** @return array<string, true> */
    public function changedAttributes(): array
    {
        return $this->changedAttributes;
    }

    public function extractDataFromPatchOp(Request $request): array
    {
        $this->changedAttributes = [];

        $model = $this->query instanceof Model ? $this->query : $this->query?->firstOrFail();
        abort_unless($model, 404);

        $metadata = SchemaMetadataCache::for($this->schema);
        $data = $metadata->normalizeAttributes($this->schema::fromModel($model)->toArray());
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $operations = array_change_key_case($body)['operations'] ?? null;

        if (! is_array($operations) || ! array_is_list($operations) || $operations === []) {
            throw new ScimErrorException(ScimBadRequestErrorType::InvalidSyntax);
        }

        foreach ($operations as $operation) {
            if (! is_array($operation)) {
                throw new ScimErrorException(ScimBadRequestErrorType::InvalidSyntax);
            }

            $op = $operation['op'] ?? null;
            $attributeOperation = is_string($op) ? ScimPatchOp::tryFrom(strtolower($op)) : null;
            $path = $operation['path'] ?? null;
            $value = $operation['value'] ?? null;

            if ($attributeOperation === null || ($path !== null && ! is_string($path))) {
                throw new ScimErrorException(ScimBadRequestErrorType::InvalidSyntax);
            }

            if ($path === null || $path === '') {
                if ($attributeOperation === ScimPatchOp::Remove) {
                    throw new ScimErrorException(ScimBadRequestErrorType::NoTarget);
                }

                if (! is_array($value) || array_is_list($value)) {
                    throw new ScimErrorException(ScimBadRequestErrorType::InvalidValue);
                }

                foreach ($metadata->normalizeAttributes($value) as $attribute => $item) {
                    $data = $this->applyOperation($data, $attributeOperation, $attribute, $item, true);
                }

                continue;
            }

            $data = $this->applyOperation($data, $attributeOperation, $path, $value, array_key_exists('value', $operation));
        }

        return $data;
    }

    private function applyOperation(array $data, ScimPatchOp $operation, string $path, mixed $value, bool $hasValue): array
    {
        [$root] = $this->parsePath($path);
        $parameter = SchemaMetadataCache::for($this->schema)->parameters[$root] ?? null;
        if ($parameter?->isReadOnly || in_array($root, ['id', 'meta'], true)) {
            throw new ScimErrorException(ScimBadRequestErrorType::Mutability);
        }

        $this->changedAttributes[$root] = true;

        if ($operation !== ScimPatchOp::Remove && ! $hasValue) {
            throw new ScimErrorException(ScimBadRequestErrorType::InvalidValue);
        }

        return match ($operation) {
            ScimPatchOp::Add => $this->addValueToPath($data, $path, $value),
            ScimPatchOp::Replace => $this->replaceValueInPath($data, $path, $value),
            ScimPatchOp::Remove => $hasValue
                ? $this->removeValueAtPath($data, $path, $value)
                : $this->removeValueAtPath($data, $path),
        };
    }

    public function setValueAt(array &$data, string $path, mixed $newValue, bool $replace = false): void
    {
        [$root, $filter, $subPath] = $this->parsePath($path);

        if ($filter === null) {
            $path = $subPath === null ? $root : $root.'.'.$this->canonicalSubPath($data[$root] ?? [], $subPath);
            data_set($data, $path, $newValue, $replace);

            return;
        }

        [$filterPath, $operator, $filterValue] = $this->parseFilter($filter);

        if ($operator !== 'eq') {
            throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter);
        }

        $items = $data[$root] ?? [];
        $matched = false;

        foreach ($items as $index => $item) {
            if (! $this->matchesFilter($item, $filterPath, $operator, $filterValue)) {
                continue;
            }

            if ($subPath === null) {
                $items[$index] = $newValue;
            } else {
                $value = $item instanceof Arrayable ? $item->toArray() : (array) $item;
                data_set($value, $this->canonicalSubPath($value, $subPath), $newValue);
                $items[$index] = $value;
            }

            $matched = true;
        }

        if (! $matched) {
            if ($subPath === null) {
                $items[] = $newValue;
            } else {
                $item = [];
                data_set($item, $filterPath, $filterValue);
                data_set($item, $subPath, $newValue);
                $items[] = $item;
            }
        }

        $data[$root] = $items;
    }

    public function addValueToPath(array $data, string $path, mixed $value): array
    {
        [$root, $filter, $subPath] = $this->parsePath($path);

        if ($filter === null && $subPath === null && $this->isMultiValued($root, $data[$root] ?? null)) {
            $newItems = is_array($value) && array_is_list($value) ? $value : [$value];
            $value = array_merge($data[$root] ?? [], $newItems);
        }

        $this->setValueAt($data, $path, $value, true);

        return $data;
    }

    public function replaceValueInPath(array $data, string $path, mixed $value): array
    {
        [$root, $filter] = $this->parsePath($path);
        if ($filter !== null) {
            [$filterPath, $operator, $filterValue] = $this->parseFilter($filter);
            if ($operator !== 'eq') {
                throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter);
            }

            $matches = array_filter((array) ($data[$root] ?? []), fn ($item) => $this->matchesFilter($item, $filterPath, $operator, $filterValue));
            if ($matches === []) {
                throw new ScimErrorException(ScimBadRequestErrorType::NoTarget);
            }
        }

        $this->setValueAt($data, $path, $value, true);

        return $data;
    }

    public function removeValueAtPath(array $data, string $path, mixed $value = null): array
    {
        [$root, $filter, $subPath] = $this->parsePath($path);
        $current = $data[$root] ?? null;

        if ($filter !== null) {
            [$filterPath, $operator, $filterValue] = $this->parseFilter($filter);

            foreach ((array) $current as $index => $item) {
                if (! $this->matchesFilter($item, $filterPath, $operator, $filterValue)) {
                    continue;
                }

                if ($subPath === null) {
                    unset($current[$index]);
                } else {
                    $item = $item instanceof Arrayable ? $item->toArray() : (array) $item;
                    data_forget($item, $this->canonicalSubPath($item, $subPath));
                    $current[$index] = $item;
                }
            }

            $data[$root] = array_values((array) $current);
        } elseif ($subPath !== null) {
            data_forget($data, $root.'.'.$this->canonicalSubPath($current, $subPath));
        } elseif ($this->isMultiValued($root, $current)) {
            if (func_num_args() === 2) {
                $data[$root] = [];
            } else {
                $items = is_array($value) && array_is_list($value) ? $value : [$value];
                $ids = array_filter(array_map($this->itemId(...), $items), fn ($id) => $id !== null);
                $data[$root] = array_values(array_filter(
                    (array) $current,
                    fn ($item) => ! in_array($this->itemId($item), $ids, true)
                ));
            }
        } else {
            $data[$root] = null;
        }

        return $data;
    }

    private function itemId(mixed $item): ?string
    {
        $value = is_scalar($item) ? $item : $this->valueAt($item, 'value');

        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    private function isMultiValued(string $attribute, mixed $value): bool
    {
        $parameter = SchemaMetadataCache::for($this->schema)->parameters[$attribute] ?? null;
        $type = $parameter?->parentType;
        if ($type instanceof NullableType) {
            $type = $type->getWrappedType();
        }

        return (is_array($value) && array_is_list($value))
            || $parameter?->scimAttribute?->multiValued
            || $parameter?->isRelationship
            || $type instanceof CollectionType;
    }

    /** @return array{string, ?string, ?string} */
    private function parsePath(string $path): array
    {
        $filter = null;
        $subPath = null;

        if (preg_match('/^([^\[\]]+)\[(.+)\](?:\.([\w.$-]+))?$/D', $path, $matches)) {
            $path = $matches[1];
            $filter = $matches[2];
            $subPath = $matches[3] ?? null;
        }

        // A SCIM extension path may qualify the attribute with its schema URN.
        if (str_starts_with(strtolower($path), 'urn:')) {
            $path = Str::afterLast($path, ':');
        }

        if ($filter === null && str_contains($path, '.')) {
            [$path, $subPath] = explode('.', $path, 2);
        }

        if (! preg_match('/^[\w$-]+$/D', $path) || ($subPath !== null && ! preg_match('/^[\w$-]+(?:\.[\w$-]+)*$/D', $subPath))) {
            throw new ScimErrorException(ScimBadRequestErrorType::InvalidPath);
        }

        return [SchemaMetadataCache::for($this->schema)->canonicalAttribute($path), $filter, $subPath];
    }

    private function canonicalSubPath(mixed $data, string $path): string
    {
        $keys = [];

        foreach (explode('.', $path) as $segment) {
            $item = $data instanceof Arrayable ? $data->toArray() : (array) $data;

            foreach (array_keys($item) as $key) {
                if (strcasecmp((string) $key, $segment) === 0) {
                    $segment = (string) $key;
                    break;
                }
            }

            $keys[] = $segment;
            $data = $item[$segment] ?? null;
        }

        return implode('.', $keys);
    }

    private function valueAt(mixed $item, string $path): mixed
    {
        $data = $item instanceof Arrayable ? $item->toArray() : (array) $item;

        return data_get($data, $this->canonicalSubPath($data, $path));
    }

    public function matchesFilterExpression(mixed $item, string $expression): bool
    {
        return $this->matchesFilter($item, ...$this->parseFilter($expression));
    }

    /** @return array{string, string, string} */
    private function parseFilter(string $expression): array
    {
        if (! preg_match('/^([\w$.-]+)\s+(eq|ne|co|sw|ew)\s+(.+)$/iD', trim($expression), $parts)) {
            throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter);
        }

        $value = trim($parts[3]);
        if (str_starts_with($value, '"')) {
            $value = json_decode($value);
            if (! is_string($value)) {
                throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter);
            }
        } else {
            $value = trim($value, "'");
        }

        return [$parts[1], strtolower($parts[2]), $value];
    }

    private function matchesFilter(mixed $item, string $path, string $operator, string $filter): bool
    {
        $value = $this->valueAt($item, $path);
        if (! is_scalar($value)) {
            return false;
        }

        if (is_bool($value)) {
            $normalized = SCIM::normalizeBoolean($filter);

            return match ($operator) {
                'eq' => $value === $normalized,
                'ne' => $value !== $normalized,
                default => false,
            };
        }

        return match ($operator) {
            'eq' => (string) $value === $filter,
            'ne' => (string) $value !== $filter,
            'co' => str_contains((string) $value, $filter),
            'sw' => str_starts_with((string) $value, $filter),
            'ew' => str_ends_with((string) $value, $filter),
        };
    }
}
