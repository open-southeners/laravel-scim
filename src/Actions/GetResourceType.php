<?php

namespace OpenSoutheners\LaravelScim\Actions;

use OpenSoutheners\LaravelScim\Http\Resources\ScimSchemaResourceTypeResource;
use OpenSoutheners\LaravelScim\Repository;

final class GetResourceType
{
    public function __invoke(string $id, Repository $repository): ScimSchemaResourceTypeResource
    {
        foreach ($repository->all() as $entry) {
            if (strcasecmp($id, $entry['schema']::getSchemaName()) === 0) {
                return new ScimSchemaResourceTypeResource($entry['schema']);
            }
        }

        abort(404);
    }
}
