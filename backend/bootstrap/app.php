<?php

use App\Http\ApiErrorResponse;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureCurrentBrowserSession;
use App\Http\Middleware\RequireHttps;
use App\Http\Middleware\RequireTrustedOrigin;
use App\Http\SecurityResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([AssignRequestId::class, RequireTrustedOrigin::class]);
        $middleware->append(RequireHttps::class);
        $middleware->trustHosts(static function (): array {
            $host = parse_url((string) config('app.url'), PHP_URL_HOST);

            return is_string($host) ? ['^'.preg_quote($host, '/').'$'] : [];
        }, subdomains: false);
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);
        $middleware->statefulApi();
        $middleware->throttleApi('biophlo-api');
        $middleware->api(append: [EnsureCurrentBrowserSession::class]);
        $middleware->web(append: [EnsureCurrentBrowserSession::class]);
        $middleware->redirectGuestsTo(null);
        $middleware->redirectUsersTo(static fn () => abort(409, 'Already signed in.'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['token', 'nonce', 'code', 'secret', 'recovery_code', 'recovery_codes', 'current_password', 'file']);
        $exceptions->report(static function (Throwable $exception): void {
            $id = app()->bound('request') ? request()->attributes->get(AssignRequestId::ATTRIBUTE) : null;
            Log::error('BIOPHLO internal failure.', [
                'request_id' => is_string($id) ? $id : null,
                'exception_type' => class_basename($exception),
            ]);
        })->stop();
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => RequireTrustedOrigin::protectedSurface($request) || $request->expectsJson(),
        );
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            if (RequireTrustedOrigin::protectedSurface($request)) {
                $response = ApiErrorResponse::redact($response);
            }
            $id = $request->attributes->get(AssignRequestId::ATTRIBUTE);
            if (is_string($id)) {
                $response->headers->set(AssignRequestId::HEADER, $id);
            }

            return SecurityResponse::apply($request, $response);
        });
    })
    ->create();
