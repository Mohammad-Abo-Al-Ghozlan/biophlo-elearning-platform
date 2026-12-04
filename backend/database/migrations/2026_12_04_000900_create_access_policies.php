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
        $db = DB::connection('pgsql_migrations');

        $schema->create('biophlo.permissions', function (Blueprint $table): void {
            $table->string('key', 80)->primary();
        });
        $schema->create('biophlo.role_permissions', function (Blueprint $table): void {
            $table->foreignUuid('role_id')->constrained('biophlo.roles')->cascadeOnDelete();
            $table->string('permission_key', 80);
            $table->foreign('permission_key')->references('key')->on('biophlo.permissions')->restrictOnDelete();
            $table->primary(['role_id', 'permission_key']);
        });
        $schema->create('biophlo.course_instructors', function (Blueprint $table): void {
            $table->foreignUuid('course_id')->constrained('biophlo.courses')->cascadeOnDelete();
            $table->foreignUuid('instructor_id')->constrained('biophlo.users')->restrictOnDelete();
            $table->primary(['course_id', 'instructor_id']);
            $table->index('instructor_id');
            $table->timestampTz('created_at')->useCurrent();
        });
        // Preserve existing unverified imports for explicit reconciliation, but constrain all future writes.
        $db->statement('ALTER TABLE biophlo.courses ADD CONSTRAINT courses_instructor_identity_fk FOREIGN KEY (instructor_id) REFERENCES biophlo.users(id) NOT VALID');
        $db->statement('ALTER TABLE biophlo.cohort_members ADD CONSTRAINT cohort_members_learner_identity_fk FOREIGN KEY (learner_id) REFERENCES biophlo.users(id) NOT VALID');

        $admin = [
            'manage-taxonomies', 'manage-courses', 'assign-course-instructor', 'manage-cohorts', 'assign-cohort-learner',
            'manage-notification-templates', 'manage-badge-definitions', 'manage-badge-rewards',
            'manage-course-prerequisites', 'manage-course-prerequisite-overrides', 'publish-course', 'manage-media',
        ];
        $matrix = [
            'owner' => [...$admin, 'manage-roles', 'award-badges'],
            'admin' => [...$admin, 'award-badges'],
            'instructor' => ['edit-assigned-courses', 'manage-own-media'],
            'learner' => ['use-learning'],
        ];
        foreach ($matrix as $key => $grants) {
            $role = $db->table('biophlo.roles')->where('key', $key)->value('id');
            if ($role === null) {
                $role = (string) Str::uuid7();
                $db->table('biophlo.roles')->insert(['id' => $role, 'key' => $key]);
            }
            foreach ($grants as $grant) {
                $db->table('biophlo.permissions')->insertOrIgnore(['key' => $grant]);
                $db->table('biophlo.role_permissions')->insert(['role_id' => $role, 'permission_key' => $grant]);
            }
        }
        $db->statement(<<<'SQL'
            INSERT INTO biophlo.course_instructors (course_id, instructor_id)
            SELECT c.id, c.instructor_id FROM biophlo.courses c JOIN biophlo.users u ON u.id = c.instructor_id
            JOIN biophlo.user_roles ur ON ur.user_id = u.id JOIN biophlo.roles r ON r.id = ur.role_id
            WHERE r.key = 'instructor' AND u.status = 'active' AND u.email_verified_at IS NOT NULL
            SQL);
        $db->statement('GRANT SELECT ON biophlo.permissions, biophlo.role_permissions TO biophlo_runtime');
        $db->statement('GRANT SELECT, INSERT, DELETE ON biophlo.course_instructors TO biophlo_runtime');

        $db->unprepared(<<<'SQL'
            CREATE FUNCTION biophlo.protect_final_owner() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
            BEGIN
                IF TG_TABLE_NAME = 'user_roles' THEN
                    IF NOT EXISTS (SELECT 1 FROM biophlo.roles WHERE id = OLD.role_id AND key = 'owner') THEN
                        RETURN NULL;
                    END IF;
                ELSE
                    IF OLD.status <> 'active' OR OLD.email_verified_at IS NULL
                       OR (NEW.status = 'active' AND NEW.email_verified_at IS NOT NULL)
                       OR NOT EXISTS (
                         SELECT 1 FROM biophlo.user_roles ur JOIN biophlo.roles r ON r.id = ur.role_id
                         WHERE ur.user_id = OLD.id AND r.key = 'owner'
                       ) THEN
                        RETURN NULL;
                    END IF;
                END IF;
                -- Real row write: concurrent removals serialize, even at stricter isolation.
                UPDATE biophlo.roles SET key = key WHERE key = 'owner';
                IF NOT EXISTS (
                    SELECT 1 FROM biophlo.users u JOIN biophlo.user_roles ur ON ur.user_id = u.id
                    JOIN biophlo.roles r ON r.id = ur.role_id
                    WHERE r.key = 'owner' AND u.status = 'active' AND u.email_verified_at IS NOT NULL
                ) THEN
                    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'At least one active verified owner is required';
                END IF;
                RETURN NULL;
            END;
            $$;
            REVOKE ALL ON FUNCTION biophlo.protect_final_owner() FROM PUBLIC;
            CREATE TRIGGER preserve_final_owner_membership AFTER DELETE OR UPDATE ON biophlo.user_roles
                FOR EACH ROW EXECUTE FUNCTION biophlo.protect_final_owner();
            CREATE TRIGGER preserve_final_owner_identity AFTER UPDATE OF status, email_verified_at ON biophlo.users
                FOR EACH ROW EXECUTE FUNCTION biophlo.protect_final_owner();
            SQL);
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $db = DB::connection('pgsql_migrations');
        $db->statement('DROP TRIGGER IF EXISTS preserve_final_owner_membership ON biophlo.user_roles');
        $db->statement('DROP TRIGGER IF EXISTS preserve_final_owner_identity ON biophlo.users');
        $db->statement('DROP FUNCTION IF EXISTS biophlo.protect_final_owner()');
        $db->statement('ALTER TABLE biophlo.cohort_members DROP CONSTRAINT IF EXISTS cohort_members_learner_identity_fk');
        $db->statement('ALTER TABLE biophlo.courses DROP CONSTRAINT IF EXISTS courses_instructor_identity_fk');
        foreach (['course_instructors', 'role_permissions', 'permissions'] as $table) {
            $schema->dropIfExists('biophlo.'.$table);
        }
        // Existing operator-managed role memberships are not removed by rollback.
    }
};
