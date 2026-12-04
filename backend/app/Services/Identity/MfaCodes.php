<?php

namespace App\Services\Identity;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;

final class MfaCodes
{
    public function __construct(private readonly TwoFactorAuthenticationProvider $fortify) {}

    /** @return array{secret: string, uri: string} */
    public function enrollment(string $email): array
    {
        $secret = (new Google2FA)->generateSecretKey(32);

        return ['secret' => $secret, 'uri' => $this->fortify->qrCodeUrl(Config::string('app.name'), $email, $secret)];
    }

    public function step(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, int $after): ?int
    {
        if (preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            return null;
        }
        // Keep replay state per account under our database row lock, not in a cache shared between accounts.
        $step = (new Google2FA)->verifyKeyNewer($secret, $code, $after, 1, intdiv(now()->timestamp, 30));

        return is_int($step) && $step > $after ? $step : null;
    }

    /** @return array{codes: list<string>, encrypted: string} */
    public function newRecovery(): array
    {
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $codes[] = bin2hex(random_bytes(10));
        }

        return ['codes' => $codes, 'encrypted' => $this->encryptDigests(array_map($this->digest(...), $codes))];
    }

    public function consume(#[\SensitiveParameter] string $encrypted, #[\SensitiveParameter] string $code): ?string
    {
        if (preg_match('/\A[0-9a-fA-F]{20}\z/', $code) !== 1) {
            return null;
        }
        $digests = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        $provided = $this->digest($code);
        foreach ($digests as $index => $digest) {
            if (hash_equals($digest, $provided)) {
                unset($digests[$index]);

                return $this->encryptDigests(array_values($digests));
            }
        }

        return null;
    }

    private function digest(#[\SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', strtolower($code), Config::string('app.key'));
    }

    /** @param list<string> $digests */
    private function encryptDigests(array $digests): string
    {
        return Crypt::encryptString(json_encode($digests, JSON_THROW_ON_ERROR));
    }
}
