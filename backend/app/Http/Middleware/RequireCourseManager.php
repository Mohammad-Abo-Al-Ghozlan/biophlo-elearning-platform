<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final class RequireCourseManager
{
    public const ABILITY = 'manage-courses';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_if($user === null, 401);

        $id = $request->route('id');
        $module = $request->route('moduleId');
        Gate::forUser($user)->authorize(self::ABILITY, [
            is_string($id) ? $id : null,
            is_string($module) ? $module : null,
            $request->isMethod('GET') || $request->isMethod('HEAD'),
        ]);

        return $next($request);
    }
}
