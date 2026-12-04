<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

final class RequireTrustedOrigin
{
    public static function protectedSurface(Request $request): bool
    {
        return $request->is('api/*', 'login', 'logout', 'register', 'email/*', 'forgot-password', 'reset-password', 'mfa', 'mfa/*', 'sanctum/*');
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (self::protectedSurface($request) && $request->headers->has('Origin')) {
            $origins = $request->headers->all('Origin');
            abort_unless(count($origins) === 1 && in_array($origins[0], Config::array('cors.allowed_origins'), true), 403, 'Origin not allowed.');
        }

        return $next($request);
    }
}
