<?php

namespace App\Services\Mcp;

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Session\Session;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Inertia\Support\SessionKey;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Runs one admin-panel route on behalf of a signed-in staff member, exactly
 * as the panel would: same permission middleware, FormRequest validation,
 * controller and audit logging. Only browser plumbing (cookies, CSRF, a
 * persisted session, page rendering) is left out, because the caller has
 * already been authenticated by its OAuth token.
 */
class AdminActionRunner
{
    /**
     * Middleware with no meaning outside a browser session. Everything not
     * listed still runs, so new protections on a route apply here too.
     *
     * @var list<class-string>
     */
    private const BROWSER_MIDDLEWARE = [
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        HandleAppearance::class,
        HandleInertiaRequests::class,
        AddLinkHeadersForPreloadedAssets::class,
    ];

    public function __construct(
        private readonly Application $app,
        private readonly Router $router,
    ) {}

    /**
     * @param  array<string, mixed>  $params  URL parameters
     * @param  array<string, mixed>  $input  query string (reads) or body (writes)
     * @param  array<string, UploadedFile|list<UploadedFile>>  $files
     * @return array{message: string|null, data: array<array-key, mixed>|null}
     *
     * @throws AdminActionException
     */
    public function run(User $user, Route $route, array $params = [], array $input = [], array $files = [], ?string $idempotencyKey = null): array
    {
        $outerRequest = $this->app->make('request');
        $outerGuard = Auth::getDefaultDriver();
        /** @var Session $session */
        $session = $this->app->make('session.store');

        Auth::shouldUse('web');
        Auth::guard('web')->setUser($user);

        try {
            $headers = $idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey];
            $response = $this->dispatch($route, $params, $input, $files, $headers, $session);
            $data = $this->responseData($response);

            if (isset($data['component'], $data['props'])) {
                $data = [...$data['props'], ...$this->deferredProps($data, $route, $params, $input, $session)];
                unset($data['errors']);
            }

            $this->throwOnSessionErrors($session);

            /** @var array{type?: string, message?: string}|null $toast */
            $toast = $session->get(SessionKey::FLASH_DATA, [])['toast'] ?? null;

            if (($toast['type'] ?? null) === 'error') {
                throw new AdminActionException($toast['message'] ?? 'The admin panel refused this action.');
            }

            return ['message' => $toast['message'] ?? null, 'data' => $data];
        } catch (AdminActionException $e) {
            throw $e;
        } catch (ValidationException $e) {
            throw new AdminActionException($this->describeErrors($e->errors()), previous: $e);
        } catch (UrlGenerationException $e) {
            throw new AdminActionException('Missing URL parameter. This action needs params: '.implode(', ', $route->parameterNames()).'.', previous: $e);
        } catch (ModelNotFoundException $e) {
            throw new AdminActionException('No record exists with that id.', previous: $e);
        } catch (AuthorizationException $e) {
            throw new AdminActionException('Your staff role does not allow this action.', previous: $e);
        } catch (HttpExceptionInterface $e) {
            throw new AdminActionException(match ($e->getStatusCode()) {
                403 => $e->getMessage() ?: 'Your staff role does not allow this action.',
                404 => 'Nothing was found for those params.',
                default => $e->getMessage() ?: "The admin panel answered HTTP {$e->getStatusCode()}.",
            }, previous: $e);
        } catch (Throwable $e) {
            report($e);

            throw new AdminActionException('The admin panel hit an unexpected error. It has been logged. Read the record again before retrying, in case part of the change was saved.', previous: $e);
        } finally {
            // The session is never persisted; clear it so one call's toast or
            // errors cannot leak into the next within the same process.
            $session->flush();
            $this->app->instance('request', $outerRequest);
            Auth::shouldUse($outerGuard);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $input
     * @param  array<string, UploadedFile|list<UploadedFile>>  $files
     * @param  array<string, string>  $headers
     */
    private function dispatch(Route $route, array $params, array $input, array $files, array $headers, Session $session): Response
    {
        $method = $route->methods()[0];
        $known = array_intersect_key($params, array_flip($route->parameterNames()));

        $request = Request::create(
            route((string) $route->getName(), $known),
            $method,
            $input,
            files: $files,
            server: ['REMOTE_ADDR' => $this->app->make('request')->ip() ?? '127.0.0.1'],
        );

        $request->headers->add(['Accept' => 'application/json', 'X-Inertia' => 'true', ...$headers]);
        $request->setLaravelSession($session);

        $this->app->instance('request', $request);
        $request->setUserResolver(fn (?string $guard = null): mixed => Auth::guard($guard ?? 'web')->user());

        $matched = $this->router->getRoutes()->match($request);
        $request->setRouteResolver(fn (): Route => $matched);
        $this->app->instance(Route::class, $matched);

        $middleware = array_filter(
            $this->router->gatherRouteMiddleware($matched),
            fn (mixed $name): bool => ! is_string($name) || ! $this->isBrowserMiddleware($name),
        );

        return (new Pipeline($this->app))
            ->send($request)
            ->through([TrimStrings::class, ConvertEmptyStringsToNull::class, ...array_values($middleware)])
            ->then(fn (Request $request): Response => $this->router->prepareResponse($request, $matched->run()));
    }

    private function isBrowserMiddleware(string $name): bool
    {
        foreach (self::BROWSER_MIDDLEWARE as $class) {
            if (is_a(explode(':', $name)[0], $class, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Some screens load their main data in a second request (Inertia deferred
     * props). Make that request too, so a read returns the whole screen.
     *
     * @param  array<array-key, mixed>  $page
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function deferredProps(array $page, Route $route, array $params, array $input, Session $session): array
    {
        $deferred = array_merge(...array_values($page['deferredProps'] ?? []));

        if ($deferred === []) {
            return [];
        }

        $response = $this->dispatch($route, $params, $input, [], [
            'X-Inertia-Partial-Component' => (string) $page['component'],
            'X-Inertia-Partial-Data' => implode(',', $deferred),
        ], $session);

        return array_intersect_key($this->responseData($response)['props'] ?? [], array_flip($deferred));
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function responseData(Response $response): ?array
    {
        if ($response instanceof JsonResponse) {
            $data = $response->getData(true);

            if ($response->isSuccessful()) {
                return is_array($data) ? $data : ['value' => $data];
            }

            throw new AdminActionException(isset($data['errors']) && is_array($data['errors'])
                ? $this->describeErrors($data['errors'])
                : (string) ($data['message'] ?? "The admin panel answered HTTP {$response->getStatusCode()}."));
        }

        // A redirect is how every panel form reports "done".
        if ($response->isRedirection()) {
            return null;
        }

        throw new AdminActionException("The admin panel gave an unexpected answer (HTTP {$response->getStatusCode()}).");
    }

    private function throwOnSessionErrors(Session $session): void
    {
        $errors = $session->get('errors');

        if ($errors instanceof ViewErrorBag && $errors->any()) {
            /** @var MessageBag $bag */
            $bag = $errors->getBag('default');

            throw new AdminActionException($this->describeErrors($bag->toArray()));
        }
    }

    /**
     * @param  array<string, array<int, string>|string>  $errors
     */
    private function describeErrors(array $errors): string
    {
        $lines = collect($errors)->map(fn (array|string $messages, string $field): string => "- {$field}: ".implode(' ', (array) $messages));

        return "Nothing was saved. Fix these fields and try again:\n".$lines->implode("\n");
    }
}
