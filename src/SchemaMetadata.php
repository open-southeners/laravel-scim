<?php

namespace OpenSoutheners\LaravelScim;

use ReflectionProperty;
use Symfony\Component\TypeInfo\Type;

final readonly class SchemaMetadata
{
    /**
     * @param  array<string, ParameterMetadata>  $parameters  Constructor params keyed by name
     * @param  ReflectionProperty[]  $properties  All public properties (for toArray)
     * @param  array<string, string>  $modelAttributeMap  scimName → modelAttribute
     * @param  ParameterMetadata[]  $relationshipParams  Only params with modelRelationship
     * @param  ParameterMetadata[]  $writableParams  Non-relationship, non-readOnly params
     */
    public function __construct(
        public array $parameters,
        public array $properties,
        public array $modelAttributeMap,
        public array $relationshipParams,
        public array $writableParams,
    ) {
    }

    public function canonicalAttribute(string $name): string
    {
        foreach ($this->properties as $property) {
            if (strcasecmp($property->getName(), $name) === 0) {
                return $property->getName();
            }
        }

        return $name;
    }

    public function normalizeAttributes(array $data): array
    {
        $normalized = [];

        foreach ($data as $name => $value) {
            if (is_string($name) && str_starts_with(strtolower($name), 'urn:') && is_array($value)) {
                foreach ($value as $attribute => $attributeValue) {
                    $normalized[$this->canonicalAttribute((string) $attribute)] = $attributeValue;
                }
            } else {
                $normalized[$this->canonicalAttribute((string) $name)] = $value;
            }
        }

        return $normalized;
    }
}
