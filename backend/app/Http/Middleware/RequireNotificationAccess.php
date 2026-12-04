<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class RequireNotificationAccess
{
    public const MANAGE_TEMPLATES = 'manage-notification-templates';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, ?string $ability = null): Response
    {
        $actor = self::actor($request);
        if ($ability !== null) {
            Gate::forUser($actor)->authorize($ability);
        }

        return $next($request);
    }

    public static function recipientId(Request $request): string
    {
        $id = self::actor($request)->getAuthIdentifier();
        abort_unless(is_string($id) && Str::isUuid($id), 403);

        return strtolower($id);
    }

    private static function actor(Request $request): Authenticatable
    {
        $actor = $request->user();
        abort_unless($actor instanceof Authenticatable, 401);

        return $actor;
    }
}
