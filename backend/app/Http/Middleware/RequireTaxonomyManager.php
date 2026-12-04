<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final class RequireTaxonomyManager
{
    public const ABILITY = 'manage-taxonomies';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_if($user === null, 401);

        // The identity/permissions workstream defines this capability. No grant means a denial.
        Gate::forUser($user)->authorize(self::ABILITY);

        return $next($request);
    }
}
