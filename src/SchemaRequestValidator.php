<?php

namespace OpenSoutheners\LaravelScim;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OpenSoutheners\LaravelScim\Actions\Schemas\ExtractPropertiesFromSchema;
use OpenSoutheners\LaravelScim\Enums\ScimAttributeMutability;
use OpenSoutheners\LaravelScim\Enums\ScimAttributeUniqueness;
use OpenSoutheners\LaravelScim\Enums\ScimBadRequestErrorType;
use OpenSoutheners\LaravelScim\Exceptions\ScimErrorException;
use OpenSoutheners\LaravelScim\Support\SCIM;

class SchemaRequestValidator
{
    /**
     * @param  class-string<ScimSchema>  $schema
     */
    public function __construct(
        protected string $schema,
        protected Builder|Model|null $query = null,
    ) {
    }

    public function fromRequest(Request $request, SchemaPatchOperator $patchOperator): ScimSchema
    {
        $attributes = app(ExtractPropertiesFromSchema::class)->handle($this->schema);
        $metadata = SchemaMetadataCache::for($this->schema);
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $data = $this->flattenExtensionNamespaces($body);
        $schemas = array_change_key_case($body)['schemas'] ?? [];
        $isPatchOp = in_array('urn:ietf:params:scim:api:messages:2.0:PatchOp', (array) $schemas, true);

        if ($isPatchOp) {
            $data = $patchOperator->extractDataFromPatchOp($request);
        }

        $input = $isPatchOp ? array_intersect_key($data, $patchOperator->changedAttributes()) : $data;
        $rules = ['externalId' => ['nullable', 'string']];

        foreach ($attributes as $attribute) {
            $name = $attribute['name'];

            if (($attribute['mutability'] ?? null) === ScimAttributeMutability::ReadOnly->value
                || ($isPatchOp && ! array_key_exists($name, $input))) {
                continue;
            }

            // Omitted fields on an update keep their stored values. Required scalar
            // attributes still reject an explicit null when present.
            $rules[$name][] = $attribute['required'] ? 'required' : 'nullable';

            if ($attribute['type'] === 'boolean' && array_key_exists($name, $input)) {
                $input[$name] = SCIM::normalizeBoolean($input[$name]);
            }

            $rules[$name][] = match ($attribute['type']) {
                'string' => 'string',
                'integer' => 'integer',
                'boolean' => 'boolean',
                'dateTime' => 'date',
                'decimal' => 'numeric',
                'binary' => 'file',
                'reference' => 'exists',
                'complex' => 'array',
                default => throw new InvalidArgumentException('Invalid type: '.$attribute['type']),
            };

            if (($attribute['uniqueness'] ?? null) === ScimAttributeUniqueness::Server->value) {
                $model = $this->query instanceof Builder ? $this->query->getModel() : $this->query;
                $column = $metadata->modelAttributeMap[$name] ?? $name;
                $unique = Rule::unique($model->getTable(), $column);

                $current = $this->query instanceof Model
                    ? $this->query
                    : ($request->route('id') !== null ? $this->query?->first() : null);

                $rules[$name][] = $current ? $unique->ignoreModel($current) : $unique;
            }
        }

        try {
            $validated = Validator::validate($input, $rules);
        } catch (ValidationException $exception) {
            foreach ($exception->validator->failed() as $name => $checks) {
                if (isset($checks['Unique'])) {
                    throw new ScimErrorException(ScimBadRequestErrorType::Uniqueness, Response::HTTP_CONFLICT, $exception->validator->errors()->first($name));
                }
            }

            throw $exception;
        }
        $schema = $this->schema::create($isPatchOp ? $validated + $data : $validated);
        $schema->setRequestAttributes($validated);

        return $schema;
    }

    protected function flattenExtensionNamespaces(array $data): array
    {
        return SchemaMetadataCache::for($this->schema)->normalizeAttributes($data);
    }

    public function newSchema(Request|Model $input, SchemaPatchOperator $patchOperator): ScimSchema
    {
        if ($input instanceof Request) {
            return $this->fromRequest($input, $patchOperator);
        }

        return $this->schema::fromModel($input);
    }
}
