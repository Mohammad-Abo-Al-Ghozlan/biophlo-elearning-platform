<?php

namespace App\Actions\Auth;

use Closure;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AttemptActiveLogin
{
    public function __construct(private readonly StatefulGuard $guard) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $values = $request->validate([
            'email' => ['required', 'string', 'ascii', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'max:128'],
            'remember' => ['missing'],
        ]);

        // Laravel's session guard performs the credential check and rotates the session.
        if (! $this->guard->attempt([
            'email' => Str::lower(trim($values['email'])),
            'password' => $values['password'],
            'status' => 'active',
        ], false)) {
            throw ValidationException::withMessages(['email' => trans('auth.failed')]);
        }

        return $next($request);
    }
}
