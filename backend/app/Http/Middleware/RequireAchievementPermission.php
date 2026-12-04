<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final class RequireAchievementPermission
{
    public const MANAGE_BADGES = 'manage-badge-definitions';

    public const MANAGE_REWARDS = 'manage-badge-rewards';

    public const AWARD_BADGES = 'award-badges';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $user = $request->user();
        abort_if($user === null, 401);
        Gate::forUser($user)->authorize($ability);

        return $next($request);
    }
}
