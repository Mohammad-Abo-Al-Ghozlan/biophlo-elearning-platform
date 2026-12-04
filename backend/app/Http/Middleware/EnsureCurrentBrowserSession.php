<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Identity\BrowserSessions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureCurrentBrowserSession
{
    public function __construct(private readonly BrowserSessions $sessions) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession()) {
            $user = $request->user('web');
            if ($user instanceof User && ! $this->sessions->isCurrent($request, $user)) {
                $this->sessions->discard($request);
                abort(401, 'This session is no longer active.');
            }
        }

        return $next($request);
    }
}
