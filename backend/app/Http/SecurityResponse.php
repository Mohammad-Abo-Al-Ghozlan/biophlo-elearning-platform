<?php

namespace App\Http;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SecurityResponse
{
    public static function apply(Request $request, Response $response): Response
    {
        $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($request->isSecure() && ! app()->environment(['local', 'testing'])) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }
        if ($request->is('api/v1/me', 'api/v1/me/*', 'api/v1/admin/*', 'api/v1/media/*', 'api/v1/learning/*', 'api/v1/questions*', 'api/v1/conversations*',
            'login', 'logout', 'register', 'email/*', 'forgot-password', 'reset-password', 'mfa', 'mfa/*', 'sanctum/*')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
