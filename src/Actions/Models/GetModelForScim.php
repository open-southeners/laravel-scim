<?php

namespace OpenSoutheners\LaravelScim\Actions\Models;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenSoutheners\LaravelScim\SchemaMapper;

final class GetModelForScim
{
    public function __invoke(
        Request $request,
        SchemaMapper $mapper,
        string $schema,
        string $id,
    ) {
        $model = $mapper->getResult();

        Gate::forUser($request->user())
            ->authorize('scim.' . $model->getTable() . '.view', [$model]);

        return $mapper;
    }
}
