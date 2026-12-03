<?php

namespace OpenSoutheners\LaravelScim\Http\Resources;

use OpenSoutheners\LaravelScim\Support\SCIM;

class ScimSchemaResourceTypeResource extends ScimSchemaResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        $name = $this->resource::getSchemaName();
        $schemas = $this->resource::getSchemaUrns();

        return [
            'schemas' => [
                'urn:ietf:params:scim:schemas:core:2.0:ResourceType'
            ],
            'id' => $name,
            'name' => $name,
            'description' => $this->resource::getSchemaDescription(),
            'schema' => $schemas[0],
            'schemaExtensions' => array_map(fn ($urn) => ['schema' => $urn, 'required' => false], array_slice($schemas, 1)),
            'endpoint' => '/'.SCIM::resourceSegment($this->resource),
            'meta' => [
                'location' => route('scim.v2.ResourceTypes.show', ['id' => $name]),
                'resourceType' => 'ResourceType'
            ]
        ];
    }
}
