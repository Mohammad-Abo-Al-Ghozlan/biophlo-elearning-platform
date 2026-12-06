<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'pgsql_migrations';

    private const GRANTS = [
        'owner' => ['operate-accounts', 'view-user-directory', 'view-security-audit', 'manage-site-settings', 'manage-enrollments', 'manage-runtime', 'moderate-communications', 'manage-support', 'view-reports', 'manage-exports', 'manage-data-operations'],
        'admin' => ['operate-accounts', 'view-user-directory', 'view-security-audit', 'manage-site-settings', 'manage-enrollments', 'manage-runtime', 'moderate-communications', 'manage-support', 'view-reports', 'manage-exports', 'manage-data-operations'],
        'instructor' => ['view-assigned-reporting'],
    ];

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        $db = DB::connection($this->connection);
        $schema->create('biophlo.user_profiles', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('biophlo.users')->cascadeOnDelete();
            $table->string('display_name', 120)->nullable();
            $table->foreignUuid('avatar_media_id')->nullable()->constrained('biophlo.media')->restrictOnDelete();
            $table->jsonb('preferences')->default('{}');
        });
        $schema->create('biophlo.security_audit', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('actor_id')->nullable();
            $table->uuid('target_id')->nullable();
            $table->uuid('request_id')->nullable();
            $table->string('action', 60);
            $table->jsonb('details')->default('{}');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['action', 'created_at']);
            $table->index(['target_id', 'created_at']);
            $table->index(['created_at', 'id']);
        });
        $schema->create('biophlo.staff_invitations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('invited_by')->constrained('biophlo.users')->restrictOnDelete();
            $table->string('email', 254);
            $table->string('role', 16);
            $table->char('digest', 64)->unique();
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
        });
        $db->statement("ALTER TABLE biophlo.staff_invitations ADD CONSTRAINT staff_invitation_role CHECK (role IN ('admin', 'instructor'))");
        $db->statement('GRANT SELECT, INSERT, UPDATE ON biophlo.user_profiles TO biophlo_runtime');
        $db->statement('GRANT SELECT, INSERT ON biophlo.security_audit, biophlo.staff_invitations TO biophlo_runtime');
        $db->statement('GRANT UPDATE (revoked_at) ON biophlo.staff_invitations TO biophlo_runtime');
        foreach (self::GRANTS as $role => $permissions) {
            $roleId = $db->table('biophlo.roles')->where('key', $role)->value('id');
            foreach ($permissions as $permission) {
                $db->table('biophlo.permissions')->insertOrIgnore(['key' => $permission]);
                $db->table('biophlo.role_permissions')->insert(['role_id' => $roleId, 'permission_key' => $permission]);
            }
        }
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION biophlo.audit_browser_session() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog AS $$
            BEGIN
                INSERT INTO biophlo.security_audit (id, actor_id, target_id, action)
                VALUES (NEW.id, NEW.user_id, NEW.user_id, 'session.' || NEW.event);
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER security_audit_session AFTER INSERT ON biophlo.session_history
            FOR EACH ROW EXECUTE FUNCTION biophlo.audit_browser_session();

            CREATE FUNCTION biophlo.operate_account(actor uuid, target uuid, operation text, value text)
            RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
            DECLARE owner_role boolean;
            BEGIN
                IF actor = target THEN RETURN FALSE; END IF;
                PERFORM id FROM biophlo.users WHERE id IN (actor, target) ORDER BY id FOR UPDATE;
                SELECT bool_or(r.key = 'owner') INTO owner_role
                FROM biophlo.users u JOIN biophlo.user_roles ur ON ur.user_id = u.id
                JOIN biophlo.roles r ON r.id = ur.role_id
                WHERE u.id = actor AND u.status = 'active' AND u.email_verified_at IS NOT NULL AND r.key IN ('owner', 'admin');
                IF owner_role IS NULL OR NOT EXISTS (SELECT 1 FROM biophlo.users WHERE id = target)
                  OR EXISTS (SELECT 1 FROM biophlo.user_roles ur JOIN biophlo.roles r ON r.id = ur.role_id
                    WHERE ur.user_id = target AND (r.key = 'owner' OR (r.key = 'admin' AND NOT owner_role)))
                THEN RETURN FALSE; END IF;
                IF operation = 'status' AND value IN ('active', 'suspended') THEN
                    UPDATE biophlo.users SET status = value, updated_at = statement_timestamp() WHERE id = target;
                ELSIF operation = 'role' AND owner_role AND value IN ('learner', 'instructor', 'admin') THEN
                    DELETE FROM biophlo.user_roles WHERE user_id = target AND role_id IN (SELECT id FROM biophlo.roles WHERE key IN ('admin', 'instructor'));
                    INSERT INTO biophlo.user_roles (user_id, role_id) SELECT target, id FROM biophlo.roles WHERE key IN (value, 'learner') ON CONFLICT DO NOTHING;
                ELSIF operation <> 'revoke_sessions' THEN
                    RETURN FALSE;
                END IF;
                RETURN TRUE;
            END;
            $$;
            REVOKE ALL ON FUNCTION biophlo.operate_account(uuid, uuid, text, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION biophlo.operate_account(uuid, uuid, text, text) TO biophlo_runtime;

            CREATE FUNCTION biophlo.accept_staff_invitation(target uuid, token text)
            RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
            DECLARE invitation biophlo.staff_invitations%ROWTYPE;
            BEGIN
                IF token IS NULL OR token !~ '^[0-9a-f]{64}$' THEN RETURN NULL; END IF;
                SELECT i.* INTO invitation FROM biophlo.staff_invitations i WHERE i.digest = encode(sha256(convert_to(token, 'UTF8')), 'hex')
                    AND i.expires_at > statement_timestamp() AND i.used_at IS NULL AND i.revoked_at IS NULL FOR UPDATE;
                IF NOT FOUND OR invitation.invited_by = target THEN RETURN NULL; END IF;
                PERFORM id FROM biophlo.users WHERE id IN (invitation.invited_by, target) ORDER BY id FOR UPDATE;
                IF NOT EXISTS (SELECT 1 FROM biophlo.users WHERE id = target AND status = 'active'
                    AND email_verified_at IS NOT NULL AND email = invitation.email)
                   OR NOT EXISTS (SELECT 1 FROM biophlo.users u JOIN biophlo.user_roles ur ON ur.user_id = u.id
                    JOIN biophlo.roles r ON r.id = ur.role_id
                    WHERE u.id = invitation.invited_by AND u.status = 'active' AND u.email_verified_at IS NOT NULL AND r.key = 'owner')
                THEN RETURN NULL; END IF;
                INSERT INTO biophlo.user_roles (user_id, role_id) SELECT target, id FROM biophlo.roles WHERE key = invitation.role ON CONFLICT DO NOTHING;
                UPDATE biophlo.staff_invitations SET used_at = statement_timestamp() WHERE id = invitation.id;
                RETURN invitation.id;
            END;
            $$;
            REVOKE ALL ON FUNCTION biophlo.accept_staff_invitation(uuid, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION biophlo.accept_staff_invitation(uuid, text) TO biophlo_runtime;
            SQL);
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $db = DB::connection($this->connection);
        $db->statement('DROP TRIGGER IF EXISTS security_audit_session ON biophlo.session_history');
        $db->statement('DROP FUNCTION IF EXISTS biophlo.audit_browser_session()');
        $db->statement('DROP FUNCTION IF EXISTS biophlo.operate_account(uuid, uuid, text, text)');
        $db->statement('DROP FUNCTION IF EXISTS biophlo.accept_staff_invitation(uuid, text)');
        $permissions = array_values(array_unique(array_merge(...array_values(self::GRANTS))));
        $db->table('biophlo.role_permissions')->whereIn('permission_key', $permissions)->delete();
        $db->table('biophlo.permissions')->whereIn('key', $permissions)->delete();
        foreach (['staff_invitations', 'security_audit', 'user_profiles'] as $table) {
            $schema->dropIfExists('biophlo.'.$table);
        }
    }
};
