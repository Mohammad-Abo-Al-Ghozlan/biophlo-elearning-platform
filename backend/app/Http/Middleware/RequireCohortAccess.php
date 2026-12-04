<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final class RequireCohortAccess
{
    public const MANAGE = 'manage-cohorts';

    public const VIEW = 'view-cohort';

    public const MANAGE_MEMBERS = 'manage-cohort-members';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, ?string $scopedAbility = null): Response
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $gate = Gate::forUser($user);

        if ($scopedAbility === null) {
            $gate->authorize(self::MANAGE);
        } elseif ($gate->denies(self::MANAGE)) {
            $gate->authorize($scopedAbility, [strtolower($request->route('id'))]);
        }

        return $next($request);
    }
}
