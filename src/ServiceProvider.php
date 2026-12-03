<?php

namespace OpenSoutheners\LaravelScim;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Illuminate\Validation\ValidationException;
use OpenSoutheners\LaravelScim\Enums\ScimBadRequestErrorType;
use OpenSoutheners\LaravelScim\Exceptions\ScimErrorException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ServiceProvider extends BaseServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/scim.php');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'laravel-scim');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/scim.php' => config_path('scim.php'),
            ], ['config', 'laravel-scim']);
        }

        $this->app->instance('scim', new Repository());
        $this->app->alias('scim', Repository::class);

        $this->registerScimExceptionHandling();

        $this->app->bind(SchemaMapper::class, function (Application $app) {
            $request = $app->make(Request::class);

            $schema = $app->make(Repository::class)->getByRouteSlug(
                $request->route()->parameter('schema', '')
            );

            // Maybe useless...
            $request->route()->setParameter('schemaObject', $schema);

            if (!$schema) {
                abort(404);
            }

            /** @var Builder $modelQuery */
            $modelQuery = $schema['model']::query();

            if (($modelKey = $request->route('id')) !== null) {
                SchemaQueryResolver::applySchemaScope($modelQuery, $schema['schema']);

                $modelInstance = $modelQuery->getModel();

                if (method_exists($modelInstance, 'resolveScimRouteBinding')) {
                    $binding = $modelInstance->resolveScimRouteBinding($modelKey);
                    abort_if($binding === null, 404);
                    $modelKey = $binding->getKey();
                }

                $modelQuery = $modelQuery->whereKey($modelKey)->first();
            }

            abort_unless($modelQuery, 404);

            return new SchemaMapper($schema['schema'], $modelQuery);
        });
    }

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Register SCIM-compliant error formatting for SCIM routes.
     */
    protected function registerScimExceptionHandling(): void
    {
        /** @var ExceptionHandler $handler */
        $handler = $this->app->make(ExceptionHandler::class);

        $handler->renderable(function (ValidationException $e, Request $request) {
            if ($request->routeIs('scim.v2.*')) {
                return new JsonResponse([
                    'schemas' => ScimErrorException::SCIM_SCHEMAS,
                    'status' => '400',
                    'scimType' => 'invalidValue',
                    'detail' => $e->getMessage(),
                ], Response::HTTP_BAD_REQUEST);
            }
        });

        $handler->renderable(function (UniqueConstraintViolationException $e, Request $request) {
            if ($request->routeIs('scim.v2.*')) {
                return (new ScimErrorException(ScimBadRequestErrorType::Uniqueness, Response::HTTP_CONFLICT))->render($request);
            }
        });

        $handler->renderable(function (HttpExceptionInterface $e, Request $request) {
            if ($request->routeIs('scim.v2.*')) {
                $status = $e->getStatusCode();

                return new JsonResponse([
                    'schemas' => ScimErrorException::SCIM_SCHEMAS,
                    'status' => (string) $status,
                    'detail' => ($status < 500 ? $e->getMessage() : '') ?: Response::$statusTexts[$status] ?? 'Error',
                ], $status, $e->getHeaders());
            }
        });

        $handler->renderable(function (Throwable $e, Request $request) {
            if ($request->routeIs('scim.v2.*') && ! $e instanceof HttpExceptionInterface
                && ! $e instanceof HttpResponseException && ! $e instanceof AuthenticationException) {
                return new JsonResponse([
                    'schemas' => ScimErrorException::SCIM_SCHEMAS,
                    'status' => '500',
                ], Response::HTTP_INTERNAL_SERVER_ERROR, ['Content-Type' => 'application/scim+json']);
            }
        });
    }
}
