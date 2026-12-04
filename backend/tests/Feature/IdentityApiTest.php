<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class IdentityApiTest extends PostgresTestCase
{
    private const PASSWORD = 'Temporary test identity only!';

    private const COOKIE = 'biophlo_session';

    /** @var list<string> */
    private array $emails = [];

    protected function setUp(): void
    {
        parent::setUp();

        Config::set([
            'app.url' => 'https://biophlo.example.test',
            'sanctum.stateful' => ['biophlo.example.test'],
            'session.driver' => 'biophlo-database',
            'session.secure' => true,
        ]);
        Notification::fake();
        $this->withCredentials()->withHeader('Referer', 'https://biophlo.example.test/');
    }

    protected function tearDown(): void
    {
        try {
            if ($this->emails !== []) {
                DB::connection('pgsql_migrations')->table('biophlo.users')->whereIn('email', $this->emails)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_registration_seeds_one_learner_role_and_requires_a_signed_email_verification(): void
    {
        $email = $this->uniqueEmail();
        $input = [
            'name' => 'Fixture Learner',
            'email' => strtoupper($email),
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ];

        $this->postJson('/register', $input + ['roles' => ['staff'], 'email_verified_at' => now()->toISOString()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['roles', 'email_verified_at']);
        $this->assertFalse(User::query()->where('email', $email)->exists());

        $registered = $this->postJson('/register', $input)->assertCreated();
        $user = User::query()->where('email', $email)->firstOrFail();
        $this->assertEquals('argon2id', password_get_info($user->getAuthPassword())['algoName']);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->getAuthPassword()));
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertSessionIdentity($registered, $user);

        $notification = Notification::sent($user, VerifyEmail::class)->sole();
        $link = $notification->toMail($user)->actionUrl;
        $this->assertIsString($link);
        $this->assertStringStartsWith('https://biophlo.example.test/email/verify/', $link);

        $this->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('message', 'Email verification required.');
        $this->getJson('/api/v1/me/notifications')->assertForbidden();
        $this->getJson($link.'&changed=1')->assertForbidden();
        $expired = URL::temporarySignedRoute('verification.verify', now()->subMinute(), [
            'id' => $user->id, 'hash' => sha1($user->email),
        ], absolute: false);
        $this->getJson($expired)->assertForbidden();
        $other = $this->createFixtureUser();
        $otherLink = URL::temporarySignedRoute('verification.verify', now()->addMinute(), [
            'id' => $other->id, 'hash' => sha1($other->email),
        ], absolute: false);
        $this->getJson($otherLink)->assertForbidden();
        $this->assertFalse($user->refresh()->hasVerifiedEmail());

        $this->getJson($link)->assertNoContent();
        $this->assertTrue($user->refresh()->hasVerifiedEmail());
        $this->getJson('/api/v1/me')->assertExactJson(['data' => [
            'id' => $user->id, 'name' => 'Fixture Learner', 'email' => $email,
            'email_verified' => true, 'roles' => ['learner'],
        ]]);
        $this->getJson('/api/v1/admin/courses')->assertForbidden();
        $this->getJson('/api/v1/me/notifications')->assertOk()->assertJsonCount(0, 'data');

        $this->postJson('/logout')->assertNoContent();
        $this->postJson('/register', array_replace($input, ['email' => $email]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
        $this->assertSame(1, User::query()->where('email', $email)->count());
    }

    public function test_sign_in_rotates_the_persisted_session_and_sign_out_revokes_it(): void
    {
        $user = $this->createFixtureUser();
        $csrf = $this->getJson('/sanctum/csrf-cookie')->assertNoContent()->assertCookie('XSRF-TOKEN');
        $before = $this->cookie($csrf);
        $this->withCookie(self::COOKIE, $before->getValue());

        $login = $this->postJson('/login', [
            'email' => strtoupper($user->email), 'password' => self::PASSWORD,
        ])->assertOk()->assertExactJson(['two_factor' => false]);
        $after = $this->cookie($login);
        $this->assertNotSame($before->getValue(), $after->getValue());
        $this->assertDatabaseMissing('biophlo.sessions', ['id' => $before->getValue()]);
        $this->assertTrue($after->isHttpOnly());
        $this->assertTrue($after->isSecure());
        $this->assertSame('', $after->getDomain() ?? '');
        $this->assertSame('lax', $after->getSameSite());
        $this->assertSessionIdentity($login, $user);

        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
        DB::connection('pgsql_migrations')->table('biophlo.users')->where('id', $user->id)->update(['status' => 'suspended']);
        Auth::forgetGuards();
        $this->getJson('/api/v1/me/notification-preferences')->assertForbidden();
        $this->postJson('/logout')->assertNoContent();
        $this->assertDatabaseMissing('biophlo.sessions', ['id' => $after->getValue()]);
        Auth::forgetGuards();
        $this->withCookie(self::COOKIE, $after->getValue())
            ->getJson('/api/v1/me')
            ->assertUnauthorized();
    }

    public function test_unknown_wrong_password_and_suspended_accounts_have_the_same_failure(): void
    {
        $active = $this->createFixtureUser();
        $suspended = $this->createFixtureUser('suspended');
        $reject = fn (string $email, string $password): TestResponse => $this->postJson('/login', [
            'email' => $email, 'password' => $password,
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $unknown = $reject($this->uniqueEmail(), self::PASSWORD);
        $reject($active->email, 'Not the test password')->assertExactJson($unknown->json());
        $reject($suspended->email, self::PASSWORD)->assertExactJson($unknown->json());
    }

    public function test_repeated_login_failures_are_rate_limited(): void
    {
        $login = ['email' => $this->uniqueEmail(), 'password' => self::PASSWORD];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/login', $login)->assertUnprocessable();
        }
        $this->postJson('/login', $login)->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_identity_constraints_reject_invalid_values_and_references(): void
    {
        $user = $this->createFixtureUser();
        $migrator = DB::connection('pgsql_migrations');
        $users = $migrator->table('biophlo.users')->where('id', $user->id);
        $memberships = $migrator->table('biophlo.user_roles');
        $learner = $migrator->table('biophlo.roles')->where('key', 'learner')->value('id');
        $membership = ['user_id' => $user->id, 'role_id' => $learner];
        $memberships->insert($membership);

        $this->assertConstraintRejected('23514', fn () => $users->update(['email' => strtoupper($user->email)]));
        $this->assertConstraintRejected('23514', fn () => $users->update(['status' => 'unknown']));
        $this->assertConstraintRejected('23505', fn () => $memberships->insert($membership));
        $this->assertConstraintRejected('23503', fn () => $memberships->insert([
            'user_id' => $user->id, 'role_id' => (string) Str::uuid7(),
        ]));
    }

    public function test_database_restricts_registration_to_the_learner_role(): void
    {
        $user = $this->createFixtureUser();
        $staff = (string) Str::uuid7();
        $migrator = DB::connection('pgsql_migrations');
        $migrator->table('biophlo.roles')->insert(['id' => $staff, 'key' => 'test_staff']);

        try {
            DB::table('biophlo.user_roles')->insert(['user_id' => $user->id, 'role_id' => $staff]);
            $this->fail('The runtime unexpectedly assigned a non-learner role.');
        } catch (QueryException $exception) {
            $this->assertSame('42501', $exception->getCode());
        } finally {
            $migrator->table('biophlo.user_roles')->where('role_id', $staff)->delete();
            $migrator->table('biophlo.roles')->where('id', $staff)->delete();
        }
    }

    private function createFixtureUser(string $status = 'active'): User
    {
        $email = $this->uniqueEmail();
        $id = (string) Str::uuid7();
        DB::connection('pgsql_migrations')->table('biophlo.users')->insert([
            'id' => $id, 'name' => 'Fixture Learner', 'email' => $email,
            'status' => $status, 'email_verified_at' => now(), 'password' => Hash::make(self::PASSWORD),
        ]);

        return User::query()->findOrFail($id);
    }

    private function uniqueEmail(): string
    {
        $email = Str::lower((string) Str::ulid()).'@example.test';
        $this->emails[] = $email;

        return $email;
    }

    private function assertConstraintRejected(string $code, callable $write): void
    {
        try {
            $write();
            $this->fail('PostgreSQL accepted an invalid identity record.');
        } catch (QueryException $exception) {
            $this->assertSame($code, $exception->getCode());
        }
    }

    private function cookie(TestResponse $response): Cookie
    {
        $cookie = $response->getCookie(self::COOKIE);
        $this->assertInstanceOf(Cookie::class, $cookie);

        return $cookie;
    }

    private function assertSessionIdentity(TestResponse $response, User $user): void
    {
        $id = $this->cookie($response)->getValue();
        $row = DB::table('biophlo.sessions')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame($user->id, $row->user_id);
        $this->assertStringNotContainsString($user->id, base64_decode($row->payload));
        $this->withCookie(self::COOKIE, $id);
        Auth::forgetGuards();
    }
}
