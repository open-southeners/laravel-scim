<?php

namespace OpenSoutheners\LaravelScim\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use OpenSoutheners\LaravelScim\Actions\Schemas\GetModelScimAttributesMap;
use OpenSoutheners\LaravelScim\Enums\ScimBadRequestErrorType;
use OpenSoutheners\LaravelScim\Exceptions\ScimErrorException;

class ApplyScimFiltersToQuery
{
    /**
     * @param Builder $query
     * @param class-string<\OpenSoutheners\LaravelScim\ScimSchema> $schema
     */
    public function handle($query, Request $request, string $schema): void
    {
        $attributesMap = array_change_key_case(app(GetModelScimAttributesMap::class)->handle($schema));
        $attributesMap['id'] = $query->getModel()->getQualifiedKeyName();
        $attributesMap['externalid'] = $schema::getExternalIdColumn();

        $filterAttributeOperators = '/( and | or | not )/im';

        $requestFilters = $request->get('filter', '');

        $filters = preg_split($filterAttributeOperators, $requestFilters, -1);

        preg_match_all($filterAttributeOperators, $requestFilters, $matches, PREG_SET_ORDER, 0);

        foreach ($filters as $i => $filter) {
            [$field, $filterOperator, $value] = explode(' ', trim($filter), 3) + ['', 'eq', ''];

            if (! $field) {
                continue;
            }

            $value = trim($value, '"');

            $attributeOperator = strtolower(trim($matches[$i - 1][0] ?? 'and'));

            $attribute = $attributesMap[strtolower($field)] ?? throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter);
            $filterOperator = strtolower($filterOperator);

            $operator = match ($filterOperator) {
                'eq' => '=',
                'ne' => '<>',
                'co' => 'LIKE',
                'sw' => 'LIKE',
                'pr' => 'NOT NULL',
                'gt' => '>',
                'ge' => '>=',
                'lt' => '<',
                'le' => '<=',
                default => throw new ScimErrorException(ScimBadRequestErrorType::InvalidFilter),
            };

            if ($operator === 'LIKE') {
                $value = "%{$value}%";
            }

            $attributeOperator = match ($attributeOperator) {
                'not' => null,
                default => $attributeOperator,
            };

            if ($filterOperator === 'pr') {
                $query->whereNotNull(columns: $attribute, boolean: $attributeOperator);

                continue;
            }

            $query->where($attribute, $operator, $value, $attributeOperator);
        }
    }
}
