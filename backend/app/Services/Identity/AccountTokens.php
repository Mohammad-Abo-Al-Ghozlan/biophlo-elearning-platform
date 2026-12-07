<?php

namespace App\Services\Identity;

use App\Enums\SecurityNotice;
use App\Models\User;
use App\Notifications\PasswordResetLink;
use App\Services\MailOutbox;
use App\Services\NotificationPublisher;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

use function Illuminate\Support\defer;

final class AccountTokens
{
    private const RESET = 'biophlo.password_reset_tokens';

    private const VERIFY = 'biophlo.email_verification_tokens';

    public function __construct(
        private readonly BrowserSessions $sessions,
        private readonly NotificationPublisher $notifications,
        private readonly MailOutbox $mail,
    ) {}

    public function verificationUrl(User $recipient): string
    {
        $expires = now()->addMinutes(60);
        $nonce = DB::transaction(function () use ($recipient, $expires): string {
            $user = User::query()->lockForUpdate()->findOrFail($recipient->id);
            abort_unless($user->status === 'active' && ! $user->hasVerifiedEmail(), 409, 'Verification is not available.');

            return $this->issue(self::VERIFY, $user->id, $expires);
        });

        return $this->origin().URL::temporarySignedRoute('verification.verify', $expires, [
            'id' => $recipient->id, 'hash' => sha1($recipient->getEmailForVerification()), 'nonce' => $nonce,
        ], absolute: false);
    }

    public function verify(User $actor, string $id, string $hash, string $nonce): void
    {
        DB::transaction(function () use ($actor, $id, $hash, $nonce): void {
            $user = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($user->id === $id && $user->status === 'active' && ! $user->hasVerifiedEmail()
                && hash_equals(sha1($user->getEmailForVerification()), $hash)
                && $this->matches(self::VERIFY, $user->id, $nonce), 403, 'The verification link is invalid or already used.');
            DB::table(self::VERIFY)->where('user_id', $user->id)->delete();
            $user->markEmailAsVerified();
        });
        $actor->refresh();
        event(new Verified($actor));
    }

    public function sendReset(string $email): void
    {
        $delivery = DB::transaction(function () use ($email): ?array {
            $user = User::query()->where('email', $email)->where('status', 'active')->lockForUpdate()->first();
            if ($user === null) {
                return null;
            }
            $token = $this->issue(self::RESET, $user->id, now()->addMinutes(30));
            // The fragment is read by the UI and is not sent in the browser's navigation request.
            $url = $this->origin().'/auth/reset-password#'.http_build_query(['email' => $user->email, 'token' => $token], encoding_type: PHP_QUERY_RFC3986);
            if (MailOutbox::shouldQueue()) {
                $this->mail->enqueue('reset', $user->email, 'Reset your password within 30 minutes: '.$url, now()->addMinutes(30));

                return null;
            }

            return [$user, $url];
        });
        if ($delivery !== null) {
            [$user, $url] = $delivery;
            defer(static function () use ($user, $url): void {
                try {
                    $user->notify(new PasswordResetLink($url));
                } catch (TransportExceptionInterface) {
                    Log::warning('Password recovery mail delivery failed.');
                }
            });
        }
    }

    public function reset(string $email, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): void
    {
        DB::transaction(function () use ($email, $token, $password): void {
            $user = User::query()->where('email', $email)->where('status', 'active')->lockForUpdate()->first();
            if ($user === null || ! $this->matches(self::RESET, $user->id, $token)) {
                throw ValidationException::withMessages(['token' => 'The reset link is invalid or expired.']);
            }
            $user->forceFill(['password' => Hash::make($password)])->save();
            DB::table(self::RESET)->where('user_id', $user->id)->delete();
            DB::table(self::VERIFY)->where('user_id', $user->id)->delete();
            $this->sessions->revokeLocked($user->id, 'password_reset');
            $this->notifications->publishSecurityNotice($user->id, SecurityNotice::PasswordChanged);
            if (MailOutbox::shouldQueue()) {
                $this->mail->enqueue('security', $user->email, 'Your BIOPHLO password was changed. Review your account security if this was not you. Reference: '.Str::uuid7(), now()->addHours(12));
            }
        });
    }

    private function issue(string $table, string $id, Carbon $expiry): string
    {
        $token = bin2hex(random_bytes(32));
        DB::table($table)->upsert([
            'user_id' => $id, 'digest' => hash('sha256', $token), 'expires_at' => $expiry->utc(),
        ], ['user_id'], ['digest', 'expires_at']);

        return $token;
    }

    private function matches(string $table, string $id, #[\SensitiveParameter] string $token): bool
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            return false;
        }
        $record = DB::table($table)->where('user_id', $id)->where('expires_at', '>', now()->utc())->first(['digest']);

        return $record !== null && hash_equals((string) $record->digest, hash('sha256', $token));
    }

    private function origin(): string
    {
        return rtrim(Config::string('app.url'), '/');
    }
}
