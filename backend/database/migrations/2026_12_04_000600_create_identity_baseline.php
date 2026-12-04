<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    protected $connection = 'pgsql_migrations';

    public function up(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $schema->create('biophlo.users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->string('email', 254)->unique();
            $table->string('password', 255);
            $table->string('status', 16)->default('active');
            $table->timestampTz('email_verified_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        $schema->create('biophlo.roles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('key', 40)->unique();
            $table->timestampTz('created_at')->useCurrent();
        });

        $schema->create('biophlo.user_roles', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->constrained('biophlo.users')->cascadeOnDelete();
            $table->foreignUuid('role_id')->constrained('biophlo.roles')->restrictOnDelete();
            $table->primary(['user_id', 'role_id']);
            $table->index('role_id');
            $table->timestampTz('created_at')->useCurrent();
        });

        $schema->create('biophlo.sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignUuid('user_id')->nullable()->index()->constrained('biophlo.users')->cascadeOnDelete();
            $table->text('payload');
            $table->integer('last_activity')->index();
        });

        $db = DB::connection('pgsql_migrations');
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.users
              ADD CONSTRAINT users_status_check CHECK (status IN ('active', 'suspended')),
              ADD CONSTRAINT users_name_check CHECK (btrim(name) <> ''),
              ADD CONSTRAINT users_email_canonical_check CHECK (email <> '' AND email = lower(btrim(email)))
            SQL);
        $db->statement("ALTER TABLE biophlo.roles ADD CONSTRAINT roles_key_check CHECK (key ~ '^[a-z][a-z0-9_-]*$')");
        $db->table('biophlo.roles')->insert(['id' => (string) Str::uuid7(), 'key' => 'learner']);

        $db->statement('GRANT SELECT ON biophlo.users, biophlo.roles, biophlo.user_roles TO biophlo_runtime');
        $db->statement('GRANT INSERT (id, name, email, password, created_at, updated_at) ON biophlo.users TO biophlo_runtime');
        $db->statement('GRANT UPDATE (password, email_verified_at, updated_at) ON biophlo.users TO biophlo_runtime');
        $db->statement('GRANT INSERT ON biophlo.user_roles TO biophlo_runtime');
        $db->statement('GRANT SELECT, INSERT, UPDATE, DELETE ON biophlo.sessions TO biophlo_runtime');
        $db->statement('ALTER TABLE biophlo.user_roles ENABLE ROW LEVEL SECURITY');
        $db->statement('CREATE POLICY user_roles_runtime_read ON biophlo.user_roles FOR SELECT TO biophlo_runtime USING (true)');
        $db->statement(<<<'SQL'
            CREATE POLICY user_roles_runtime_register_learner ON biophlo.user_roles
                FOR INSERT TO biophlo_runtime
                WITH CHECK (role_id = (SELECT id FROM biophlo.roles WHERE key = 'learner'))
            SQL);
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        foreach (['sessions', 'user_roles', 'roles', 'users'] as $table) {
            $schema->dropIfExists('biophlo.'.$table);
        }
    }
};
