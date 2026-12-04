<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'pgsql_migrations';

    public function up(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $db = DB::connection('pgsql_migrations');
        foreach (['password_reset_tokens', 'email_verification_tokens'] as $name) {
            $schema->create('biophlo.'.$name, function (Blueprint $table): void {
                $table->foreignUuid('user_id')->primary()->constrained('biophlo.users')->cascadeOnDelete();
                $table->char('digest', 64);
                $table->timestampTz('expires_at')->index();
            });
            $db->statement('GRANT SELECT, INSERT, DELETE ON biophlo.'.$name.' TO biophlo_runtime');
            $db->statement('GRANT UPDATE (digest, expires_at) ON biophlo.'.$name.' TO biophlo_runtime');
        }
        $schema->create('biophlo.identity_mfa', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('biophlo.users')->cascadeOnDelete();
            $table->text('secret');
            $table->text('recovery_codes');
            $table->unsignedBigInteger('last_step');
            $table->timestampTz('confirmed_at')->useCurrent();
        });
        $schema->create('biophlo.active_sessions', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('biophlo.users')->cascadeOnDelete();
            $table->string('session_id')->unique();
            $table->boolean('mfa_verified');
            $table->timestampTz('activated_at');
        });
        $schema->create('biophlo.session_history', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('biophlo.users')->cascadeOnDelete();
            $table->string('event', 24);
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['user_id', 'created_at']);
        });
        $db->statement("ALTER TABLE biophlo.session_history ADD CONSTRAINT session_event_valid CHECK (event IN ('login', 'replaced', 'logout', 'password_reset', 'mfa_changed', 'suspended', 'roles_changed'))");
        $db->statement('GRANT SELECT, INSERT, DELETE ON biophlo.identity_mfa, biophlo.active_sessions TO biophlo_runtime');
        $db->statement('GRANT UPDATE (recovery_codes, last_step) ON biophlo.identity_mfa TO biophlo_runtime');
        $db->statement('GRANT UPDATE (session_id, mfa_verified, activated_at) ON biophlo.active_sessions TO biophlo_runtime');
        $db->statement('GRANT SELECT, INSERT ON biophlo.session_history TO biophlo_runtime');
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION biophlo.revoke_suspended_sessions() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
            BEGIN
                DELETE FROM biophlo.active_sessions WHERE user_id = NEW.id;
                DELETE FROM biophlo.sessions WHERE user_id = NEW.id;
                DELETE FROM biophlo.password_reset_tokens WHERE user_id = NEW.id;
                DELETE FROM biophlo.email_verification_tokens WHERE user_id = NEW.id;
                INSERT INTO biophlo.session_history (id, user_id, event) VALUES (gen_random_uuid(), NEW.id, 'suspended');
                RETURN NULL;
            END;
            $$;
            REVOKE ALL ON FUNCTION biophlo.revoke_suspended_sessions() FROM PUBLIC;
            CREATE TRIGGER revoke_suspended_identity AFTER UPDATE OF status ON biophlo.users
                FOR EACH ROW WHEN (NEW.status = 'suspended' AND OLD.status IS DISTINCT FROM NEW.status)
                EXECUTE FUNCTION biophlo.revoke_suspended_sessions();
            SQL);
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        DB::connection('pgsql_migrations')->statement('DROP TRIGGER IF EXISTS revoke_suspended_identity ON biophlo.users');
        DB::connection('pgsql_migrations')->statement('DROP FUNCTION IF EXISTS biophlo.revoke_suspended_sessions()');
        foreach (['session_history', 'active_sessions', 'identity_mfa', 'email_verification_tokens', 'password_reset_tokens'] as $name) {
            $schema->dropIfExists('biophlo.'.$name);
        }
    }
};
