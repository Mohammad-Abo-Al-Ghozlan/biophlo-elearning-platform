<?php

namespace App\Services\Identity;

use App\Models\User;
use App\Services\AccessPolicy;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BrowserSessions
{
    private const TABLE = 'biophlo.active_sessions';

    public const PENDING = 'biophlo.mfa.pending';

    public const ENROLLMENT = 'biophlo.mfa.enrollment';

    public function __construct(private readonly AccessPolicy $access) {}

    // All pointer writes, including password reset, take an exclusive lock on this user's row first.
    public function activateLocked(Request $request, User $user, bool $usedMfa, string $event = 'login'): void
    {
        $session = $request->session();
        $previous = DB::table(self::TABLE)->where('user_id', $user->id)->value('session_id');
        $session->forget([self::PENDING, self::ENROLLMENT]);
        $this->guard()->login($user, false);
        $session->regenerateToken();
        $id = $session->getId();
        DB::table(self::TABLE)->upsert([
            'user_id' => $user->id, 'session_id' => $id, 'mfa_verified' => $usedMfa, 'activated_at' => now()->utc(),
        ], ['user_id'], ['session_id', 'mfa_verified', 'activated_at']);
        DB::table('biophlo.sessions')->where('user_id', $user->id)->where('id', '!=', $id)->delete();
        if (is_string($previous) && $event === 'login') {
            $this->history($user->id, 'replaced');
        }
        $this->history($user->id, $event);
    }

    public function beginChallenge(Request $request, User $user): void
    {
        $session = $request->session();
        $session->forget([self::PENDING, self::ENROLLMENT]);
        $session->regenerate(true);
        $session->put(self::PENDING, [
            'user' => $user->id, 'until' => now()->addMinutes(5)->timestamp, 'proof' => $this->passwordBinding($user),
        ]);
    }

    /** @param array<string, mixed> $pending */
    public function matchesChallenge(User $user, array $pending): bool
    {
        return ($pending['user'] ?? null) === $user->id && ($pending['until'] ?? 0) > now()->timestamp
            && hash_equals($this->passwordBinding($user), (string) ($pending['proof'] ?? ''));
    }

    public function isCurrent(Request $request, User $user): bool
    {
        $record = DB::table(self::TABLE)->where('user_id', $user->id)->first(['session_id', 'mfa_verified']);

        return $user->status === 'active' && $record !== null && hash_equals((string) $record->session_id, $request->session()->getId())
            && ((bool) $record->mfa_verified || ! $this->access->staff($user));
    }

    public function logout(Request $request): void
    {
        $user = $request->user('web');
        if ($user instanceof User) {
            DB::transaction(function () use ($user, $request): void {
                User::query()->lockForUpdate()->findOrFail($user->id);
                $id = DB::table(self::TABLE)->where('user_id', $user->id)->value('session_id');
                if (is_string($id) && hash_equals($id, $request->session()->getId())) {
                    $this->revokeLocked($user->id, 'logout');
                }
            });
        }
        $this->discard($request);
    }

    public function discard(Request $request): void
    {
        $this->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    public function revokeLocked(string $id, string $event): void
    {
        DB::table(self::TABLE)->where('user_id', $id)->delete();
        DB::table('biophlo.sessions')->where('user_id', $id)->delete();
        $this->history($id, $event);
    }

    private function passwordBinding(User $user): string
    {
        return hash('sha256', $user->getAuthPassword());
    }

    private function guard(): StatefulGuard
    {
        return Auth::guard('web');
    }

    private function history(string $id, string $event): void
    {
        DB::table('biophlo.session_history')->insert(['id' => (string) Str::uuid7(), 'user_id' => $id, 'event' => $event]);
    }
}
