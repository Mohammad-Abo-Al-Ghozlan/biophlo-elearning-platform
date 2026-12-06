<?php

namespace App\Models;

use App\Services\Identity\AccountTokens;
use App\Services\MailOutbox;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

/**
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string $status
 */
final class User extends Authenticatable implements MustVerifyEmail
{
    use HasUuids, Notifiable;

    protected $table = 'biophlo.users';

    protected $hidden = ['password', 'remember_token'];

    public function sendEmailVerificationNotification(): void
    {
        if (! MailOutbox::shouldQueue()) {
            parent::sendEmailVerificationNotification();

            return;
        }
        DB::transaction(function (): void {
            $link = app(AccountTokens::class)->verificationUrl($this);
            app(MailOutbox::class)->enqueue('verify', $this->email, 'Verify your email within 60 minutes: '.$link, now()->addMinutes(60));
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['email_verified_at' => 'immutable_datetime'];
    }
}
