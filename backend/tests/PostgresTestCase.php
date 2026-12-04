<?php

namespace Tests;

use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

abstract class PostgresTestCase extends TestCase
{
    /** @var list<string> */
    private array $fixtureUsers = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('BIOPHLO_DISPOSABLE_DB') !== '1'
            || Config::string('database.connections.pgsql.host') !== '127.0.0.1'
            || Config::string('database.connections.pgsql.database') !== 'biophlo_ci') {
            $this->fail('The postgres suite requires an explicitly disposable biophlo_ci database on 127.0.0.1.');
        }
    }

    protected function fixtureUser(string $role = 'learner', string $password = 'Fixture security passphrase!', bool $verified = true): User
    {
        $id = (string) Str::uuid7();
        $this->fixtureUsers[] = $id;
        $db = DB::connection('pgsql_migrations');
        $db->table('biophlo.users')->insert([
            'id' => $id, 'name' => 'Synthetic fixture',
            'email' => Str::lower((string) Str::ulid()).'@example.test', 'password' => Hash::make($password),
            'email_verified_at' => $verified ? now() : null,
        ]);
        $roleId = $db->table('biophlo.roles')->where('key', $role)->value('id');
        $db->table('biophlo.user_roles')->insert(['user_id' => $id, 'role_id' => $roleId]);

        return User::query()->findOrFail($id);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->fixtureUsers !== []) {
                $migration = DB::connection('pgsql_migrations');
                $migration->table('biophlo.notifications')->whereIn('recipient_id', $this->fixtureUsers)->delete();
                $migration->table('biophlo.users')->whereIn('id', $this->fixtureUsers)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }
}
