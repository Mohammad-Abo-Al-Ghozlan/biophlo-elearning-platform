<?php

use App\Http\Middleware\AssignRequestId;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);
        $middleware->statefulApi();
        $middleware->redirectGuestsTo(null);
        $middleware->redirectUsersTo(static fn () => abort(409, 'Already signed in.'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*', 'register', 'login', 'logout', 'sanctum/*', 'email/*')
                || $request->expectsJson(),
        );
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            $id = $request->attributes->get(AssignRequestId::ATTRIBUTE);
            if (is_string($id)) {
                $response->headers->set(AssignRequestId::HEADER, $id);
            }
            if ($request->is('api/v1/me', 'api/v1/me/*', 'register', 'login', 'logout', 'sanctum/*', 'email/*')) {
                $response->headers->set('Cache-Control', 'no-store, private');
            }

            return $response;
        });
    })
    ->create();
