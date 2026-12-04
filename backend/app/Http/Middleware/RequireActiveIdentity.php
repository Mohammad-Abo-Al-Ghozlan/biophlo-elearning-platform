<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireActiveIdentity
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, ?string $state = null): Response
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');
        abort_unless($user->status === 'active', 403, 'Account unavailable.');
        if ($state === 'verified') {
            abort_unless($user->hasVerifiedEmail(), 403, 'Email verification required.');
        }

        return $next($request);
    }
}
