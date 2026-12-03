<?php

namespace OpenSoutheners\LaravelScim\Http\Resources;

use Exception;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Resources\Json\JsonResource;
use OpenSoutheners\LaravelScim\Enums\ScimBadRequestErrorType;
use OpenSoutheners\LaravelScim\Exceptions\ScimErrorException;
use OpenSoutheners\LaravelScim\ScimSchema;
use OpenSoutheners\LaravelScim\Support\SCIM;

class ScimObjectResource extends JsonResource
{
    /**
     * The "data" wrapper that should be applied.
     *
     * @var string|null
     */
    public static $wrap = null;

    /**
     * Create a new resource collection instance.
     *
     * @param  mixed  $resource
     * @return ScimResourceCollection
     */
    protected static function newCollection($resource)
    {
        return new ScimResourceCollection($resource, static::class);
    }

    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        if (is_array($this->resource)) {
            return $this->resource;
        }

        if (!$this->resource instanceof Arrayable) {
            throw new Exception('API resource cannot be serialised to a schema JSON object');
        }

        $data = $this->resource->toArray();
        if (! $this->resource instanceof ScimSchema) {
            return $data;
        }

        $included = $this->attributePaths(SCIM::queryParameter($request, 'attributes'));
        $excluded = $this->attributePaths(SCIM::queryParameter($request, 'excludedAttributes'));

        if ($included && $excluded) {
            throw new ScimErrorException(ScimBadRequestErrorType::InvalidSyntax);
        }

        if ($included) {
            return $this->projectAttributes($data, [...$included, 'id', 'schemas'], true);
        }

        return $excluded
            ? $this->projectAttributes($data, array_diff($excluded, ['id', 'schemas']), false)
            : $data;
    }

    public function withResponse($request, $response): void
    {
        if ($this->resource instanceof ScimSchema && isset($this->resource->meta->url)) {
            $response->headers->set('Content-Location', $this->resource->meta->url);
        }
    }

    private function attributePaths(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        $values = is_array($value) ? $value : (is_string($value) ? explode(',', $value) : [$value]);
        $paths = [];
        foreach ($values as $path) {
            if (! is_string($path)) {
                throw new ScimErrorException(ScimBadRequestErrorType::InvalidSyntax);
            }
            if (trim($path) !== '') {
                $paths[] = strtolower(trim($path));
            }
        }

        return $paths;
    }

    private function projectAttributes(array $data, array $paths, bool $including): array
    {
        $result = [];
        foreach ($data as $name => $value) {
            $key = strtolower((string) $name);
            if (in_array($key, $paths, true)) {
                if ($including) {
                    $result[$name] = $value;
                }

                continue;
            }

            $separator = str_starts_with($key, 'urn:') ? ':' : '.';
            $children = [];
            foreach ($paths as $path) {
                if (str_starts_with($path, $key.$separator)) {
                    $children[] = substr($path, strlen($key) + 1);
                }
            }

            if ($children && is_array($value)) {
                $result[$name] = array_is_list($value)
                    ? array_map(fn ($item) => is_array($item) ? $this->projectAttributes($item, $children, $including) : $item, $value)
                    : $this->projectAttributes($value, $children, $including);
            } elseif (! $including) {
                $result[$name] = $value;
            }
        }

        return $result;
    }
}
