<?php

namespace App\Actions\Auth;

use App\Models\User;
use App\Services\AccessPolicy;
use App\Services\Identity\BrowserSessions;
use App\Services\SecurityAudit;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;

final class AttemptActiveLogin
{
    public function __construct(
        private readonly BrowserSessions $sessions,
        private readonly AccessPolicy $access,
        private readonly SecurityAudit $audit,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $values = $request->validate([
            'email' => ['required', 'string', 'ascii', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'max:128'],
            'remember' => ['missing'],
        ]);

        try {
            $pending = (new Timebox)->call(fn (): ?JsonResponse => DB::transaction(function () use ($request, $values): ?JsonResponse {
                $user = User::query()->where('email', Str::lower(trim($values['email'])))->lockForUpdate()->first();
                if ($user === null || $user->status !== 'active' || ! Hash::check($values['password'], $user->getAuthPassword())) {
                    throw ValidationException::withMessages(['email' => trans('auth.failed')]);
                }
                if (Hash::needsRehash($user->getAuthPassword())) {
                    $user->forceFill(['password' => Hash::make($values['password'])])->save();
                }
                $enrolled = DB::table('biophlo.identity_mfa')->where('user_id', $user->id)->exists();
                if ($enrolled || $this->access->staff($user)) {
                    $this->sessions->beginChallenge($request, $user);

                    return response()->json(['two_factor' => true, 'enrollment_required' => ! $enrolled], 202);
                }
                $this->sessions->activateLocked($request, $user, false);

                return null;
            }), 250000);
        } catch (ValidationException $error) {
            $this->audit->write('session.failed_login');

            throw $error;
        }

        return $pending ?? $next($request);
    }
}
