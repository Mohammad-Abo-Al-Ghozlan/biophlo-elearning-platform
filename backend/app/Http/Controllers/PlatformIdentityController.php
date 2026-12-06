<?php

namespace App\Http\Controllers;

use App\Http\PlatformResponses as Api;
use App\Models\User;
use App\Services\AccessPolicy;
use App\Services\Identity\BrowserSessions;
use App\Services\Identity\MfaCodes;
use App\Services\MailOutbox;
use App\Services\MediaVault;
use App\Services\SecurityAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class PlatformIdentityController
{
    public const LOCALES = ['en', 'ar'];

    private const DEFAULTS = [
        'locale' => 'en', 'weekly_study_minutes' => 60, 'study_reminders' => false,
        'reduced_motion' => false, 'high_contrast' => false, 'captions' => false,
    ];

    public function __construct(private readonly AccessPolicy $access, private readonly SecurityAudit $audit) {}

    public function profile(Request $request, MediaVault $vault): JsonResponse
    {
        $actor = Api::actor($request);
        $query = DB::table('biophlo.user_profiles')->where('user_id', $actor->id);
        if ($request->isMethod('PATCH')) {
            $values = Api::input($request, [
                'display_name' => ['sometimes', 'nullable', 'string', 'min:2', 'max:120'],
                'avatar_media_id' => ['sometimes', 'nullable', 'uuid'],
            ]);
            DB::transaction(function () use ($actor, $values, $vault): void {
                if (isset($values['avatar_media_id']) && ! $vault->canAttachCover($actor, $values['avatar_media_id'])) {
                    throw ValidationException::withMessages(['avatar_media_id' => 'Select an approved image.']);
                }
                if ($values !== []) {
                    DB::table('biophlo.user_profiles')->upsert(['user_id' => $actor->id] + $values, ['user_id'], array_keys($values));
                }
            });
        }
        $profile = $query->first();

        return Api::data(['display_name' => $profile->display_name ?? $actor->name, 'avatar_media_id' => $profile->avatar_media_id ?? null]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $key = ['user_id' => Api::actor($request)->id];
        $table = DB::table('biophlo.user_profiles');
        if (! $request->isMethod('PATCH')) {
            return Api::data($this->defaults($table->where($key)->value('preferences')));
        }
        $values = Api::input($request, [
            'locale' => ['sometimes', 'required', 'in:en,ar'],
            'weekly_study_minutes' => ['sometimes', 'required', 'integer', 'between:5,840'],
            'study_reminders' => ['sometimes', 'required', 'boolean:strict'],
            'reduced_motion' => ['sometimes', 'required', 'boolean:strict'],
            'high_contrast' => ['sometimes', 'required', 'boolean:strict'],
            'captions' => ['sometimes', 'required', 'boolean:strict'],
        ]);
        if (isset($values['weekly_study_minutes'])) {
            $values['weekly_study_minutes'] = (int) $values['weekly_study_minutes'];
        }

        return Api::data(DB::transaction(function () use ($table, $key, $values): array {
            $table->insertOrIgnore($key);
            $query = $table->where($key);
            $preferences = $values + $this->defaults($query->lockForUpdate()->value('preferences'));
            $query->update(['preferences' => json_encode($preferences, JSON_THROW_ON_ERROR)]);

            return $preferences;
        }));
    }

    public function directory(Request $request, ?string $kind = null, ?string $id = null): JsonResponse
    {
        $kind ??= 'users';
        $filters = $request->validate(['status' => 'sometimes|in:active,suspended', 'sort' => 'sometimes|in:newest,name', 'q' => 'sometimes|string|max:100']);
        $query = DB::table('biophlo.users as u')->select('u.id', 'u.name', 'u.email', 'u.status', 'u.email_verified_at', 'u.created_at')
            ->selectRaw('(SELECT json_agg(r.key ORDER BY r.key) FROM biophlo.user_roles ur JOIN biophlo.roles r ON r.id = ur.role_id WHERE ur.user_id = u.id) AS roles');
        if ($kind !== 'users') {
            $query->whereExists(fn ($sub) => $sub->selectRaw('1')->from('biophlo.user_roles as ur')->join('biophlo.roles as r', 'r.id', '=', 'ur.role_id')
                ->whereColumn('ur.user_id', 'u.id')->where('r.key', $kind === 'students' ? 'learner' : 'instructor'));
        }
        if ($id !== null) {
            return Api::data($this->userRecord($query->where('u.id', $id)->firstOrFail()));
        }
        if (isset($filters['status'])) {
            $query->where('u.status', $filters['status']);
        }
        if (isset($filters['q'])) {
            $query->whereRaw("strpos(lower(u.name || ' ' || u.email), lower(?)) > 0", [$filters['q']]);
        }
        $query = ($filters['sort'] ?? 'newest') === 'name' ? $query->orderBy('u.name') : $query->orderByDesc('u.created_at');

        return Api::page($query->orderBy('u.id'), $request, $this->userRecord(...));
    }

    public function stepUp(Request $request, MfaCodes $codes, BrowserSessions $sessions): JsonResponse
    {
        abort_unless($request->hasSession(), 403);
        $actor = Api::actor($request);
        $values = Api::input($request, ['current_password' => 'required|string|max:128', 'code' => 'required|digits:6']);
        DB::transaction(function () use ($actor, $codes, $sessions, $request, $values): void {
            $fresh = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($sessions->isCurrent($request, $fresh) && Hash::check($values['current_password'], $fresh->getAuthPassword()), 403);
            $query = DB::table('biophlo.identity_mfa')->where('user_id', $fresh->id);
            $factor = $query->first();
            $step = $factor === null ? null : $codes->step(Crypt::decryptString($factor->secret), $values['code'], (int) $factor->last_step);
            abort_if($step === null, 403);
            $query->update(['last_step' => $step]);
        });
        $until = now()->addMinutes(5)->timestamp;
        $request->session()->put('biophlo.staff_step_up', ['user' => $actor->id, 'session' => $request->session()->getId(), 'until' => $until]);

        return Api::data(['expires_at' => $until]);
    }

    public function operate(Request $request, BrowserSessions $sessions, string $id, string $operation): JsonResponse
    {
        $actor = $this->recentProof($request);
        $rules = ['reason' => 'required|in:security,staff_change,account_support,policy_violation,account_reinstatement'];
        if ($operation === 'status') {
            $rules['status'] = 'required|in:active,suspended';
        } elseif ($operation === 'roles') {
            $rules['role'] = 'required|in:learner,instructor,admin';
        }
        $values = Api::input($request, $rules);
        $value = $values['status'] ?? $values['role'] ?? '';
        DB::transaction(function () use ($actor, $id, $operation, $value, $values, $sessions): void {
            $command = match ($operation) {
                'status' => 'status',
                'roles' => 'role',
                default => 'revoke_sessions',
            };
            $result = DB::scalar('SELECT biophlo.operate_account(?, ?, ?, ?)', [$actor->id, $id, $command, $value]);
            abort_unless($result === true, 403);
            if (! ($command === 'status' && $value === 'suspended')) {
                $sessions->revokeLocked($id, $command === 'role' ? 'roles_changed' : 'logout');
            }
            $this->audit->write('account.'.$command, $actor->id, $id, ['value' => $value, 'reason' => $values['reason']]);
        });

        return Api::data(['id' => $id, 'operation' => $operation]);
    }

    public function invite(Request $request, MailOutbox $mail): JsonResponse
    {
        $actor = $this->recentProof($request);
        abort_unless($this->access->allows($actor, 'manage-roles'), 403);
        $values = Api::input($request, ['email' => 'required|ascii|email:rfc|max:254', 'role' => 'required|in:admin,instructor']);
        $id = (string) Str::uuid7();
        $token = bin2hex(random_bytes(32));
        $expires = now()->addHours(24);
        DB::transaction(function () use ($actor, $id, $token, $expires, $values, $mail): void {
            DB::table('biophlo.staff_invitations')->insert([
                'id' => $id, 'email' => Str::lower($values['email']), 'role' => $values['role'],
                'invited_by' => $actor->id, 'digest' => hash('sha256', $token), 'expires_at' => $expires,
            ]);
            $this->audit->write('account.invited', $actor->id, $id, ['role' => $values['role']]);
            if (MailOutbox::shouldQueue()) {
                $mail->enqueue('invitation', $values['email'], 'Sign in with this verified email and enter your one-time staff invitation code: '.$token, now()->addHours(12));
            }
        });

        return Api::data(['id' => $id, 'code' => $token, 'expires_at' => $expires->toISOString()], 201)
            ->header('Cache-Control', 'no-store');
    }

    public function revokeInvite(Request $request, string $id): JsonResponse
    {
        $actor = $this->recentProof($request);
        abort_unless($this->access->allows($actor, 'manage-roles'), 403);
        DB::transaction(function () use ($actor, $id): void {
            $count = DB::table('biophlo.staff_invitations')->where('id', $id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
            abort_unless($count === 1, 404);
            $this->audit->write('account.invitation_revoked', $actor->id, $id);
        });

        return Api::data(['id' => $id, 'revoked' => true]);
    }

    public function acceptInvite(Request $request, BrowserSessions $sessions): JsonResponse
    {
        abort_unless($request->hasSession(), 403);
        $actor = Api::actor($request);
        $data = Api::input($request, ['code' => 'required|regex:/\A[a-f0-9]{64}\z/']);
        DB::transaction(function () use ($actor, $data, $sessions): void {
            $id = DB::scalar('SELECT biophlo.accept_staff_invitation(?, ?)', [$actor->id, $data['code']]);
            abort_unless(is_string($id), 404);
            $sessions->revokeLocked($actor->id, 'roles_changed');
            $this->audit->write('account.invitation_accepted', $actor->id, $id);
        });
        $sessions->discard($request);

        return Api::data(['sign_in_required' => true]);
    }

    public function audit(Request $request): JsonResponse
    {
        $filters = $request->validate(['action' => 'sometimes|string|max:60', 'target_id' => 'sometimes|uuid']);
        $query = DB::table('biophlo.security_audit')->where($filters)->orderByDesc('created_at')->orderByDesc('id');

        return Api::page($query, $request, fn (stdClass $row): array => array_replace((array) $row, ['details' => json_decode($row->details, true, flags: JSON_THROW_ON_ERROR)]));
    }

    private function recentProof(Request $request): User
    {
        abort_unless($request->hasSession(), 403);
        $actor = Api::actor($request);
        $proof = $request->session()->get('biophlo.staff_step_up', []);
        abort_unless(($proof['user'] ?? null) === $actor->id && ($proof['session'] ?? null) === $request->session()->getId()
            && ($proof['until'] ?? 0) > now()->timestamp, 403, 'Reconfirm your password and authenticator code.');

        return $actor;
    }

    /** @return array<string, mixed> */
    private function defaults(mixed $stored): array
    {
        return (is_string($stored) ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : []) + self::DEFAULTS;
    }

    /** @return array<string, mixed> */
    private function userRecord(stdClass $row): array
    {
        return array_replace((array) $row, ['roles' => $row->roles === null ? [] : json_decode($row->roles, true, flags: JSON_THROW_ON_ERROR)]);
    }
}
