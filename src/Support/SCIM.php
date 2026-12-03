<?php

namespace OpenSoutheners\LaravelScim\Support;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSoutheners\LaravelScim\Enums\ScimAuthenticationScheme;
use OpenSoutheners\LaravelScim\Enums\ScimBadRequestErrorType;
use OpenSoutheners\LaravelScim\Exceptions\ScimErrorException;
use OpenSoutheners\LaravelScim\Repository;
use OpenSoutheners\LaravelScim\ScimSchema;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SCIM
{
    public static function schemaUri(string $suffix): string
    {
        return 'urn:ietf:params:scim:schemas:core:2.0:'.$suffix;
    }

    public static function normalizeBoolean(mixed $value): mixed
    {
        return is_string($value) ? match (strtolower($value)) {
            'true' => true,
            'false' => false,
            default => $value,
        } : $value;
    }

    /**
     * Paginate query builder using SCIM query parameters from request.
     *
     * @param class-string<\OpenSoutheners\LaravelScim\ScimSchema> $schema
     */
    public static function paginateQuery(Builder $query, Request $request, string $schema): LengthAwarePaginator
    {
        $maxResults = max(1, (int) config('scim.filter.maxResults', 100));
        $count = min($maxResults, max(0, (int) self::queryParameter($request, 'count', 10)));
        $startIndex = max(1, (int) self::queryParameter($request, 'startIndex', 1));
        $total = $query->toBase()->getCountForPagination();

        if ($count > 0 && $total > $maxResults && filled(self::queryParameter($request, 'filter'))
            && self::queryParameter($request, 'count') === null && self::queryParameter($request, 'startIndex') === null) {
            throw new ScimErrorException(ScimBadRequestErrorType::TooMany);
        }

        $items = $count === 0 ? [] : (clone $query)
            ->orderBy($query->getModel()->getQualifiedKeyName())
            ->offset($startIndex - 1)
            ->limit($count)
            ->get()
            ->map(fn ($item) => $schema::fromModel($item));

        return new LengthAwarePaginator($items, $total, max(1, $count), intdiv($startIndex - 1, max(1, $count)) + 1, [
            'path' => $request->url(),
            'scimStartIndex' => $startIndex,
        ]);
    }

    public static function queryParameter(Request $request, string $name, mixed $default = null): mixed
    {
        return $request->routeIs('scim.v2.SchemaActions.search')
            ? $request->json($name, $default)
            : $request->query($name, $default);
    }

    /** @param class-string<ScimSchema> $schema */
    public static function resourceSegment(string $schema): string
    {
        $default = Str::plural($schema::getSchemaName());
        $repository = app(Repository::class);
        if (($repository->getByRouteSlug($default)['schema'] ?? null) === $schema) {
            return $default;
        }

        $model = $repository->getModelForSchema($schema);

        return $model ? Str::plural(class_basename($model)) : $default;
    }

    /**
     * Paginate query builder using SCIM query parameters from request.
     *
     * @param class-string<\OpenSoutheners\LaravelScim\ScimObject> $class
     * @return \OpenSoutheners\LaravelScim\ScimObject
     */
    public static function validateScimObject(string $class)
    {
        try {
            /** @var array<string, mixed> $validatedData */
            $validatedData = app()->make($class::request())->validated();

            return new $class(...$validatedData);
        } catch (ValidationException $exception) {
            throw new ScimErrorException(
                type: ScimBadRequestErrorType::InvalidSyntax,
                detail: $exception->getMessage(),
                previous: $exception,
            );
        }
    }

    /**
     * Register SCIM supported authentication schemes.
     *
     * @param ScimAuthenticationScheme ...$schemes
     * @return array<ScimAuthenticationScheme>
     */
    public static function authenticationSchemes(...$schemes): array
    {
        if (!$schemes) {
            return app()->bound('scim.authentication.schemes') ? app()->make('scim.authentication.schemes') : [];
        }

        app()->bind('scim.authentication.schemes', fn () => $schemes);

        return $schemes;
    }

    public static function integrate(Exceptions $exceptions)
    {
        $exceptions->shouldRenderJsonWhen(fn($request, $e) => $request->wantsJson() || $request->routeIs('scim.v2.*'));

        $exceptions->dontReport(ScimErrorException::class);

        /**
         * @param  \Illuminate\Http\Request  $request
         * @param  \Symfony\Component\HttpFoundation\Response  $response
         * @param  \Throwable  $e
         * @return \Symfony\Component\HttpFoundation\Response
         */
        $exceptions->respond(function ($response, $e, $request) {
            if ($request->routeIs('scim.v2.*')) {
                return match (true) {
                    $e instanceof ScimErrorException => $response,
                    $e instanceof ValidationException => new JsonResponse([
                        'schemas' => ScimErrorException::SCIM_SCHEMAS,
                        'status' => '400',
                        'scimType' => 'invalidValue',
                        'detail' => $e->getMessage(),
                    ], Response::HTTP_BAD_REQUEST),
                    $e instanceof AuthenticationException => new JsonResponse([
                        'schemas' => ScimErrorException::SCIM_SCHEMAS,
                        'status' => (string) Response::HTTP_UNAUTHORIZED,
                        'detail' => 'Not authenticated or authorized',
                    ], Response::HTTP_UNAUTHORIZED),
                    $e instanceof HttpException => new JsonResponse([
                        'schemas' => ScimErrorException::SCIM_SCHEMAS,
                        'status' => (string) $e->getStatusCode(),
                        'detail' => $e->getMessage(),
                    ], $e->getStatusCode()),
                    default => $response,
                };
            }

            return $response;
        });
    }
}
