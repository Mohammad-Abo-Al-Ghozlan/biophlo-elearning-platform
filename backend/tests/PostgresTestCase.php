<?php

namespace Tests;

use App\Enums\TaxonomyType;
use App\Models\Taxonomy;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

abstract class PostgresTestCase extends TestCase
{
    /** @var list<string> */
    private array $fixtureUsers = [];

    /** @var list<string> */
    private array $fixtureTaxonomies = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('BIOPHLO_DISPOSABLE_DB') !== '1'
            || Config::string('database.connections.pgsql.host') !== '127.0.0.1'
            || Config::string('database.connections.pgsql.database') !== 'biophlo_ci') {
            $this->fail('The postgres suite requires an explicitly disposable biophlo_ci database on 127.0.0.1.');
        }
    }

    protected function fixtureUser(string $role = 'learner', string $password = 'Fixture security passphrase!', bool $verified = true, bool $providerSandbox = false): User
    {
        $id = (string) Str::uuid7();
        $this->fixtureUsers[] = $id;
        $db = DB::connection('pgsql_migrations');
        $db->table('biophlo.users')->insert([
            'id' => $id, 'name' => 'Synthetic fixture',
            'email' => Str::lower((string) Str::ulid()).($providerSandbox ? '@biophlo.example.test' : '@example.test'), 'password' => Hash::make($password),
            'email_verified_at' => $verified ? now() : null,
        ]);
        $roleId = $db->table('biophlo.roles')->where('key', $role)->value('id');
        $db->table('biophlo.user_roles')->insert(['user_id' => $id, 'role_id' => $roleId]);

        return User::query()->findOrFail($id);
    }

    /** @param array{name?: string, slug?: string, sort_order?: int, is_active?: bool} $attributes */
    protected function fixtureTaxonomy(TaxonomyType $type, array $attributes = []): Taxonomy
    {
        $taxonomy = new Taxonomy($attributes + [
            'name' => 'Synthetic taxonomy', 'slug' => 'fixture-'.Str::lower((string) Str::ulid()),
        ]);
        $taxonomy->type = $type;
        $taxonomy->save();
        $this->fixtureTaxonomies[] = $taxonomy->id;

        return $taxonomy->refresh();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->fixtureTaxonomies !== []) {
                Taxonomy::query()->whereKey($this->fixtureTaxonomies)->delete();
            }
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
