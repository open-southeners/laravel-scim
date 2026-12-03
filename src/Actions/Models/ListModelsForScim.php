<?php

namespace OpenSoutheners\LaravelScim\Actions\Models;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenSoutheners\LaravelScim\Actions\ApplyScimFiltersToQuery;
use OpenSoutheners\LaravelScim\Enums\ScimBadRequestErrorType;
use OpenSoutheners\LaravelScim\Exceptions\ScimErrorException;
use OpenSoutheners\LaravelScim\Repository;
use OpenSoutheners\LaravelScim\SchemaMapper;
use OpenSoutheners\LaravelScim\SchemaQueryResolver;

class ListModelsForScim
{
    public function __invoke(
        SchemaMapper $mapper,
        string $schema,
        Request $request,
        Repository $scim
    ) {
        $schemaClass = $scim->getByRouteSlug($schema)['schema'];

        Gate::forUser($request->user())
            ->authorize('scim.'.(new ($mapper->getModel()))->getTable().'.viewAny');

        if ($request->routeIs('scim.v2.SchemaActions.search')
            && ! in_array('urn:ietf:params:scim:api:messages:2.0:SearchRequest', (array) $request->json('schemas'), true)) {
            throw new ScimErrorException(ScimBadRequestErrorType::InvalidSyntax);
        }

        return $mapper->applyQuery(function ($query) use ($request, $schemaClass) {
            SchemaQueryResolver::applySchemaScope($query, $schemaClass);
            $query->where(fn ($filters) => app(ApplyScimFiltersToQuery::class)->handle($filters, $request, $schemaClass));
        });
    }
}
