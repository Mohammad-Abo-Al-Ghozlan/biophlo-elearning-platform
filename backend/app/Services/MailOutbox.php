<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Throwable;

final class MailOutbox
{
    public static function shouldQueue(): bool
    {
        return Config::boolean('mail.delivery.enabled') || ! app()->environment(['local', 'testing']);
    }

    public function enqueue(string $kind, string $email, #[\SensitiveParameter] string $text, Carbon $expires): string
    {
        $recipient = strtolower($email);
        $id = (string) Str::uuid7();
        $key = $this->digest($kind.'|'.$recipient.'|'.$text);
        DB::table('biophlo.mail_outbox')->insertOrIgnore([
            'id' => $id, 'kind' => $kind, 'expires_at' => $expires->utc(),
            'dedupe_key' => $key,
            'recipient_key' => $this->digest('recipient|'.$recipient),
            'encrypted_content' => Crypt::encryptString(json_encode(['to' => $recipient, 'text' => $text], JSON_THROW_ON_ERROR)),
        ]);

        return (string) DB::table('biophlo.mail_outbox')->where('dedupe_key', $key)->soleValue('id');
    }

    public function workOne(): bool
    {
        $table = DB::table('biophlo.mail_outbox');
        (clone $table)->where('state', 'pending')->where('expires_at', '<=', now()->utc())->update(['state' => 'expired', 'encrypted_content' => null]);
        if (! Config::boolean('mail.delivery.enabled') || Config::string('mail.delivery.key') === ''
            || filter_var(Config::string('mail.from.address'), FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $message = DB::transaction(function () use ($table): ?stdClass {
            $record = (clone $table)->where('state', 'pending')->where('expires_at', '>', now()->utc())
                ->whereRaw('run_after <= statement_timestamp()')->orderBy('run_after')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($record !== null) {
                (clone $table)->where('id', $record->id)->update(['run_after' => now()->addMinutes(3)->utc()]);
            }

            return $record;
        });
        if ($message === null) {
            return false;
        }
        $query = $table->where('id', $message->id)->where('state', 'pending');
        try {
            if ($message->kind === 'sandbox_check'
                && (! app()->environment(['local', 'testing']) || ! Config::boolean('learning.provider_sandbox'))) {
                $query->update(['state' => 'suppressed', 'encrypted_content' => null]);

                return true;
            }
            $suppressed = DB::table('biophlo.mail_outbox as m')->join('biophlo.delivery_events as e', 'm.provider_id', '=', 'e.provider_id')
                ->where('m.recipient_key', $message->recipient_key)->whereIn('e.type', ['email.bounced', 'email.complained'])->exists();
            if ($suppressed) {
                $query->update(['state' => 'suppressed', 'encrypted_content' => null]);

                return true;
            }
            $content = json_decode(Crypt::decryptString($message->encrypted_content), true, flags: JSON_THROW_ON_ERROR);
            if ($message->kind === 'sandbox_check' && ! in_array($content['to'], ['delivered@resend.dev', 'bounced@resend.dev'], true)) {
                $query->update(['state' => 'suppressed', 'encrypted_content' => null]);

                return true;
            }
            $subject = match ($message->kind) {
                'verify' => 'Verify your BIOPHLO email',
                'reset' => 'Reset your BIOPHLO password',
                'invitation' => 'BIOPHLO staff invitation',
                'security' => 'BIOPHLO account security notice',
                'sandbox_check' => 'BIOPHLO sandbox delivery check',
                default => throw new RuntimeException('Unknown transactional email.'),
            };
            $response = Http::connectTimeout(4)->timeout(12)->withoutRedirecting()->acceptJson()->withToken(Config::string('mail.delivery.key'))
                ->withHeader('Idempotency-Key', 'biophlo/'.$message->id)->post('https://api.resend.com/emails', [
                    'from' => Config::string('mail.from.address'), 'to' => [$content['to']], 'subject' => $subject, 'text' => $content['text'],
                ]);
            $providerId = $response->json('id');
            if ($response->successful() && is_string($providerId) && Str::isUuid($providerId)) {
                $query->update(['state' => 'sent', 'provider_id' => $providerId, 'encrypted_content' => null]);
            } elseif ($response->clientError() && ! in_array($response->status(), [408, 409, 429], true)) {
                $query->update(['state' => 'failed', 'encrypted_content' => null]);
            } else {
                throw new RuntimeException('Transactional delivery temporarily unavailable.');
            }
        } catch (Throwable $error) {
            $attempts = (int) $message->attempts + 1;
            $query->update(['attempts' => $attempts, 'run_after' => now()->addSeconds(min(1800, 30 * 2 ** $attempts))->utc()]
                + ($attempts >= 7 ? ['state' => 'failed', 'encrypted_content' => null] : []));
            report($error);
        }

        return true;
    }

    public function receive(Request $request): void
    {
        $secret = Config::string('mail.delivery.webhook_secret');
        $key = str_starts_with($secret, 'whsec_') ? base64_decode(substr($secret, 6), true) : false;
        $id = $request->header('svix-id', '');
        $timestamp = $request->header('svix-timestamp', '');
        $raw = $request->getContent();
        abort_unless(Config::boolean('mail.delivery.enabled') && is_string($key) && strlen($key) >= 24
            && preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $id)
            && preg_match('/\A\d{10}\z/', $timestamp) && abs(now()->timestamp - (int) $timestamp) <= 300
            && strlen($raw) <= 65536, 401);
        $expected = 'v1,'.base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$raw, $key, true));
        $verified = false;
        foreach (explode(' ', (string) $request->header('svix-signature')) as $signature) {
            $verified = hash_equals($expected, $signature) || $verified;
        }
        abort_unless($verified, 401);
        $type = $request->json('type');
        $providerId = $request->json('data.email_id');
        if (in_array($type, ['email.delivered', 'email.bounced', 'email.complained'], true) && is_string($providerId) && Str::isUuid($providerId)) {
            DB::table('biophlo.delivery_events')->insertOrIgnore(['id' => $id, 'provider_id' => $providerId, 'type' => $type]);
        }
    }

    private function digest(#[\SensitiveParameter] string $value): string
    {
        return hash_hmac('sha256', 'mail:'.$value, Config::string('app.key'));
    }
}
