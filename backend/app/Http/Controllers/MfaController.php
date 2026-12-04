<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccessPolicy;
use App\Services\Identity\BrowserSessions;
use App\Services\Identity\MfaCodes;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use stdClass;

final class MfaController
{
    private const TABLE = 'biophlo.identity_mfa';

    public function __construct(
        private readonly BrowserSessions $sessions,
        private readonly MfaCodes $codes,
        private readonly AccessPolicy $access,
    ) {}

    public function setup(Request $request): JsonResponse
    {
        return $this->withIdentity($request, function (User $user, bool $pending) use ($request): JsonResponse {
            abort_if($this->factor($user) !== null, 409, 'An authenticator is already enrolled.');
            if (! $pending) {
                $this->requirePassword($request, $user);
            }
            $result = $this->codes->enrollment($user->email);
            $request->session()->put(BrowserSessions::ENROLLMENT, [
                'user' => $user->id, 'until' => now()->addMinutes(5)->timestamp, 'secret' => $result['secret'],
            ]);

            return response()->json(['data' => $result], 201);
        });
    }

    public function confirm(Request $request): JsonResponse
    {
        $input = $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/']]);

        return $this->withIdentity($request, function (User $user, bool $pending) use ($request, $input): JsonResponse {
            $setup = $request->session()->get(BrowserSessions::ENROLLMENT);
            abort_unless(is_array($setup) && $setup['user'] === $user->id && $setup['until'] > now()->timestamp, 409, 'Start authenticator setup again.');
            abort_if($this->factor($user) !== null, 409, 'An authenticator is already enrolled.');
            $step = $this->codes->step($setup['secret'], $input['code'], 0);
            if ($step === null) {
                $this->rejectCode();
            }
            $recovery = $this->codes->newRecovery();
            DB::table(self::TABLE)->insert([
                'user_id' => $user->id, 'secret' => Crypt::encryptString($setup['secret']),
                'recovery_codes' => $recovery['encrypted'], 'last_step' => $step,
            ]);
            $this->sessions->activateLocked($request, $user, true, $pending ? 'login' : 'mfa_changed');

            return response()->json(['data' => ['recovery_codes' => $recovery['codes']]]);
        });
    }

    public function challenge(Request $request): Response
    {
        $input = $request->validate(['code' => ['required', 'string', 'regex:/\A(?:[0-9]{6}|[0-9a-fA-F]{20})\z/']]);

        return $this->withIdentity($request, function (User $user, bool $pending) use ($request, $input): Response {
            abort_unless($pending, 409, 'No sign-in challenge is pending.');
            $factor = $this->factor($user);
            abort_if($factor === null, 409, 'Enroll an authenticator first.');
            $step = $this->codes->step(Crypt::decryptString($factor->secret), $input['code'], (int) $factor->last_step);
            $recovery = $step === null ? $this->codes->consume($factor->recovery_codes, $input['code']) : null;
            if ($step === null && $recovery === null) {
                $this->rejectCode();
            }
            DB::table(self::TABLE)->where('user_id', $user->id)->update(
                $step === null ? ['recovery_codes' => $recovery] : ['last_step' => $step],
            );
            $this->sessions->activateLocked($request, $user, true);

            return response()->noContent();
        });
    }

    public function rotateRecovery(Request $request): JsonResponse
    {
        return $this->withIdentity($request, function (User $user, bool $pending) use ($request): JsonResponse {
            [$step] = $this->requireFreshFactor($request, $user, $pending);
            $recovery = $this->codes->newRecovery();
            DB::table(self::TABLE)->where('user_id', $user->id)->update([
                'last_step' => $step, 'recovery_codes' => $recovery['encrypted'],
            ]);

            return response()->json(['data' => ['recovery_codes' => $recovery['codes']]]);
        });
    }

    public function disable(Request $request): Response
    {
        return $this->withIdentity($request, function (User $user, bool $pending) use ($request): Response {
            abort_if($this->access->staff($user), 403, 'Staff accounts must keep MFA enabled.');
            $this->requireFreshFactor($request, $user, $pending);
            DB::table(self::TABLE)->where('user_id', $user->id)->delete();
            $this->sessions->activateLocked($request, $user, false, 'mfa_changed');

            return response()->noContent();
        });
    }

    /**
     * @template T
     *
     * @param  Closure(User, bool): T  $work
     * @return T
     */
    private function withIdentity(Request $request, Closure $work): mixed
    {
        $actor = $request->user('web');
        $pending = $request->session()->get(BrowserSessions::PENDING);
        $id = $actor instanceof User ? $actor->id : (is_array($pending) ? ($pending['user'] ?? null) : null);
        abort_unless(is_string($id), 401, 'Sign in first.');

        return DB::transaction(function () use ($request, $actor, $pending, $id, $work): mixed {
            $user = User::query()->lockForUpdate()->find($id);
            abort_unless($user instanceof User && $user->status === 'active', 401, 'Sign in again.');
            if ($actor instanceof User) {
                abort_unless($this->sessions->isCurrent($request, $user), 401, 'Sign in again.');
            } else {
                abort_unless(is_array($pending) && $this->sessions->matchesChallenge($user, $pending), 401, 'Sign in again.');
            }
            abort_unless($user->hasVerifiedEmail(), 403, 'Verify your email first.');

            return $work($user, ! $actor instanceof User);
        });
    }

    /** @return array{int, stdClass} */
    private function requireFreshFactor(Request $request, User $user, bool $pending): array
    {
        abort_if($pending, 401, 'Finish signing in first.');
        $this->requirePassword($request, $user);
        $input = $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/']]);
        $factor = $this->factor($user);
        abort_if($factor === null, 409, 'No authenticator is enrolled.');
        $step = $this->codes->step(Crypt::decryptString($factor->secret), $input['code'], (int) $factor->last_step);
        if ($step === null) {
            $this->rejectCode();
        }

        return [$step, $factor];
    }

    private function requirePassword(Request $request, User $user): void
    {
        $input = $request->validate(['current_password' => ['required', 'string', 'max:128']]);
        if (! Hash::check($input['current_password'], $user->getAuthPassword())) {
            throw ValidationException::withMessages(['current_password' => 'The password was not accepted.']);
        }
    }

    private function factor(User $user): ?stdClass
    {
        return DB::table(self::TABLE)->where('user_id', $user->id)->first();
    }

    private function rejectCode(): never
    {
        throw ValidationException::withMessages(['code' => 'The authentication code was not accepted.']);
    }
}
