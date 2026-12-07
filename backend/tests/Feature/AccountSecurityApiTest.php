<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PasswordResetLink;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use PragmaRX\Google2FA\Google2FA;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class AccountSecurityApiTest extends PostgresTestCase
{
    private const PASSWORD = 'Fixture security passphrase!';

    private const COOKIE = 'biophlo_session';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set([
            'app.url' => 'https://biophlo.example.test',
            'sanctum.stateful' => ['biophlo.example.test'],
            'session.driver' => 'biophlo-database',
        ]);
        $this->withCredentials()->withHeader('Referer', 'https://biophlo.example.test/');
    }

    public function test_reset_is_single_use_and_revokes_existing_sessions(): void
    {
        $user = $this->fixtureUser();
        $this->browser();
        $old = $this->sessionCookie($this->login($user)->assertOk());
        Notification::fake();
        $this->browser();
        $sent = $this->postJson('/forgot-password', ['email' => $user->email])->assertAccepted();
        $this->postJson('/forgot-password', ['email' => 'unknown-account@example.test'])->assertAccepted()->assertExactJson($sent->json());
        $mail = Notification::sent($user, PasswordResetLink::class)->sole()->toMail($user);
        $this->assertStringStartsWith('https://biophlo.example.test/auth/reset-password#', $mail->actionUrl);
        parse_str((string) parse_url($mail->actionUrl, PHP_URL_FRAGMENT), $fragment);
        $this->assertDatabaseHas('biophlo.password_reset_tokens', ['user_id' => $user->id, 'digest' => hash('sha256', $fragment['token'])]);
        $newPassword = 'New synthetic passphrase! 68';
        $input = $fragment + ['password' => $newPassword, 'password_confirmation' => $newPassword];
        $this->postJson('/reset-password', $input)->assertNoContent();
        $this->postJson('/reset-password', $input)->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->browser($old);
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->browser();
        $this->login($user)->assertUnprocessable();
        $this->browser($this->sessionCookie($this->login($user, $newPassword)->assertOk()));
        $this->getJson('/api/v1/me/notifications')->assertOk()->assertJsonPath('data.0.title', 'Account password changed');
    }

    public function test_staff_password_only_session_cannot_access_api_and_recovery_code_works_once(): void
    {
        $staff = $this->fixtureUser('admin');
        $this->browser($this->sessionCookie($this->login($staff)->assertAccepted()->assertJsonPath('enrollment_required', true)));
        $this->getJson('/api/v1/admin/courses')->assertUnauthorized();
        $setup = $this->postJson('/mfa/setup')->assertCreated();
        $secret = $setup->json('data.secret');
        $this->assertStringStartsWith('otpauth://totp/', $setup->json('data.uri'));
        $totp = (new Google2FA)->oathTotp($secret, intdiv(now()->timestamp, 30));
        $confirm = $this->postJson('/mfa/confirm', ['code' => $totp])->assertOk()->assertJsonCount(8, 'data.recovery_codes');
        [$firstCode, $secondCode] = $confirm->json('data.recovery_codes');
        $factor = DB::table('biophlo.identity_mfa')->where('user_id', $staff->id)->first();
        $this->assertNotSame($secret, $factor->secret);
        $this->assertStringNotContainsString($firstCode, $factor->recovery_codes);

        $first = $this->sessionCookie($confirm);
        $this->browser($first);
        $this->getJson('/api/v1/admin/courses')->assertOk();
        $this->deleteJson('/mfa')->assertForbidden();
        $this->browser();
        $this->browser($this->sessionCookie($this->login($staff)->assertAccepted()->assertJsonPath('enrollment_required', false)));
        $this->getJson('/api/v1/admin/courses')->assertUnauthorized();
        $this->postJson('/mfa/challenge', ['code' => $totp])->assertUnprocessable();
        $second = $this->sessionCookie($this->postJson('/mfa/challenge', ['code' => $firstCode])->assertNoContent());

        $this->browser($first);
        $this->getJson('/api/v1/admin/courses')->assertUnauthorized();
        $this->browser($second);
        $this->getJson('/api/v1/admin/courses')->assertOk();
        $this->browser();
        $this->browser($this->sessionCookie($this->login($staff)->assertAccepted()));
        $this->postJson('/mfa/challenge', ['code' => $firstCode])->assertUnprocessable();
        $this->postJson('/mfa/challenge', ['code' => $secondCode])->assertNoContent();
    }

    public function test_second_sign_in_replaces_the_first_and_suspension_cannot_be_undone_by_an_old_cookie(): void
    {
        $user = $this->fixtureUser();
        $first = $this->sessionCookie($this->login($user)->assertOk());
        $this->browser();
        $second = $this->sessionCookie($this->login($user)->assertOk());
        $this->assertNotSame($first, $second);
        $this->assertDatabaseHas('biophlo.active_sessions', ['user_id' => $user->id, 'session_id' => $second]);
        $this->assertDatabaseHas('biophlo.session_history', ['user_id' => $user->id, 'event' => 'replaced']);
        $this->browser($first);
        $this->postJson('/logout')->assertUnauthorized();
        $this->browser($second);
        $this->getJson('/api/v1/me')->assertOk();

        $migrator = DB::connection('pgsql_migrations')->table('biophlo.users')->where('id', $user->id);
        $migrator->update(['status' => 'suspended']);
        $this->assertDatabaseMissing('biophlo.active_sessions', ['user_id' => $user->id]);
        $this->browser($second);
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $migrator->update(['status' => 'active']);
        $this->browser($second);
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_staff_status_change_requires_recent_totp_and_emits_audit(): void
    {
        $staff = $this->fixtureUser('admin');
        $learner = $this->fixtureUser();
        $this->browser($this->sessionCookie($this->login($staff)->assertAccepted()));
        $secret = $this->postJson('/mfa/setup')->assertCreated()->json('data.secret');
        $authenticator = new Google2FA;
        $first = $authenticator->oathTotp($secret, intdiv(now()->timestamp, 30));
        $this->browser($this->sessionCookie($this->postJson('/mfa/confirm', ['code' => $first])->assertOk()));
        $path = '/api/v1/admin/users/'.$learner->id;
        $payload = ['status' => 'suspended', 'reason' => 'security'];
        $this->patchJson($path.'/status', $payload)->assertForbidden();
        $this->travel(35)->seconds();
        $next = $authenticator->oathTotp($secret, intdiv(now()->timestamp, 30));
        $this->postJson('/api/v1/admin/security/reauthenticate', ['current_password' => self::PASSWORD, 'code' => $next])->assertOk();
        $this->patchJson($path.'/roles', ['role' => 'admin', 'reason' => 'staff_change'])->assertForbidden();
        $this->patchJson($path.'/status', $payload)->assertOk();
        $this->assertDatabaseHas('biophlo.users', ['id' => $learner->id, 'status' => 'suspended']);
        $this->assertDatabaseHas('biophlo.security_audit', ['actor_id' => $staff->id, 'target_id' => $learner->id, 'action' => 'account.status']);
        $this->travelBack();
    }

    private function login(User $user, string $password = self::PASSWORD): TestResponse
    {
        return $this->postJson('/login', ['email' => $user->email, 'password' => $password]);
    }

    private function browser(string $session = ''): void
    {
        Auth::forgetGuards();
        $this->app['session']->driver()->flush();
        $this->withCookie(self::COOKIE, $session);
    }

    private function sessionCookie(TestResponse $response): string
    {
        $cookie = $response->getCookie(self::COOKIE);
        $this->assertNotNull($cookie);

        return $cookie->getValue();
    }
}
