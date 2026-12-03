<?php

namespace OpenSoutheners\LaravelScim\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use OpenSoutheners\LaravelScim\Enums\ScimBadRequestErrorType;
use OpenSoutheners\LaravelScim\Exceptions\ScimErrorException;
use OpenSoutheners\LaravelScim\SchemaMetadataCache;
use OpenSoutheners\LaravelScim\Support\SCIM;
use Symfony\Component\TypeInfo\Type\NullableType;

class ApplyScimFiltersToQuery
{
    /**
     * @param Builder $query
     * @param class-string<\OpenSoutheners\LaravelScim\ScimSchema> $schema
     */
    public function handle($query, Request $request, string $schema): void
    {
        $metadata = SchemaMetadataCache::for($schema);
        $attributesMap = array_change_key_case($metadata->modelAttributeMap);
        $parameters = array_change_key_case($metadata->parameters);
        $attributesMap['id'] = $query->getModel()->getQualifiedKeyName();
        $attributesMap['externalid'] = $schema::getExternalIdColumn();

        $filterAttributeOperators = '/\s+(and|or|not)\s+(?=(?:[^"\\\\]|\\\\.|"(?:[^"\\\\]|\\\\.)*")*$)/i';

        $requestFilters = SCIM::queryParameter($request, 'filter', '');
        if (! is_string($requestFilters)) {
            throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter);
        }

        $filters = preg_split($filterAttributeOperators, $requestFilters, -1);

        preg_match_all($filterAttributeOperators, $requestFilters, $matches, PREG_SET_ORDER, 0);

        foreach ($filters as $i => $filter) {
            [$field, $filterOperator, $value] = preg_split('/\s+/', trim($filter), 3) + ['', '', ''];

            if (! $field) {
                continue;
            }

            $attributeOperator = strtolower($matches[$i - 1][1] ?? 'and');
            $field = strtolower($field);

            $attribute = $attributesMap[$field] ?? throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter);
            $filterOperator = strtolower($filterOperator);
            $parameter = $parameters[$field] ?? null;
            $type = $parameter?->parentType;
            if ($type instanceof NullableType) {
                $type = $type->getWrappedType();
            }
            $typeName = $type !== null && method_exists($type, 'getTypeIdentifier') ? $type->getTypeIdentifier()->value : null;

            $operator = match ($filterOperator) {
                'eq' => '=',
                'ne' => '<>',
                'co' => 'LIKE',
                'sw' => 'LIKE',
                'ew' => 'LIKE',
                'pr' => 'NOT NULL',
                'gt' => '>',
                'ge' => '>=',
                'lt' => '<',
                'le' => '<=',
                default => throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter),
            };

            if ($typeName === 'bool' && ! in_array($filterOperator, ['eq', 'ne', 'pr'], true)) {
                throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter);
            }

            if ($filterOperator !== 'pr' && $value === '') {
                throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter);
            }

            $boolean = $attributeOperator === 'not' ? 'and not' : $attributeOperator;
            if ($filterOperator === 'pr') {
                $query->whereNotNull(columns: $attribute, boolean: $boolean);

                continue;
            }

            if (str_starts_with($value, '"')) {
                $value = json_decode($value);
                if (! is_string($value)) {
                    throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter);
                }
            }

            if ($typeName === 'bool') {
                $value = SCIM::normalizeBoolean($value);
                if (! is_bool($value)) {
                    throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter);
                }
            }

            $column = $query->getQuery()->getGrammar()->wrap($attribute);
            $caseInsensitive = $typeName === 'string' && ! $parameter?->scimAttribute?->caseExact;
            if ($caseInsensitive) {
                $column = "LOWER({$column})";
                $value = mb_strtolower($value);
            }

            if ($operator === 'LIKE') {
                $value = strtr((string) $value, ['!' => '!!', '%' => '!%', '_' => '!_']);
                $value = match ($filterOperator) {
                    'sw' => $value.'%',
                    'ew' => '%'.$value,
                    default => '%'.$value.'%',
                };
                $query->whereRaw("{$column} LIKE ? ESCAPE '!'", [$value], $boolean);
            } elseif ($caseInsensitive) {
                $query->whereRaw("{$column} {$operator} ?", [$value], $boolean);
            } else {
                $query->where($attribute, $operator, $value, $boolean);
            }
        }
    }
}
