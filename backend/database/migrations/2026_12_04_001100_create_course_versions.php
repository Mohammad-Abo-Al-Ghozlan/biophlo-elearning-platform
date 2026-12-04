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
        $schema->create('biophlo.course_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('course_id')->constrained('biophlo.courses')->restrictOnDelete();
            $table->foreignUuid('published_by')->constrained('biophlo.users')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->jsonb('snapshot');
            $table->timestampTz('published_at')->useCurrent();
            $table->unique(['course_id', 'version']);
            $table->unique(['id', 'course_id']);
        });
        $schema->table('biophlo.courses', function (Blueprint $table): void {
            $table->uuid('current_version_id')->nullable();
            $table->foreign(['current_version_id', 'id'], 'courses_release_matches_fk')
                ->references(['id', 'course_id'])->on('biophlo.course_versions')->restrictOnDelete();
            $table->timestampTz('scheduled_publish_at')->nullable();
            $table->foreignUuid('scheduled_by')->nullable()->constrained('biophlo.users')->restrictOnDelete();
            $table->index(['status', 'scheduled_publish_at', 'id'], 'courses_due_release_idx');
        });
        $db->statement("ALTER TABLE biophlo.course_versions ADD CONSTRAINT course_release_valid CHECK (version > 0 AND jsonb_typeof(snapshot) = 'object')");
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.courses ADD CONSTRAINT course_schedule_valid CHECK (
                (status = 'scheduled' AND scheduled_publish_at IS NOT NULL AND scheduled_by IS NOT NULL)
                OR (status <> 'scheduled' AND scheduled_publish_at IS NULL AND scheduled_by IS NULL)
            ) NOT VALID
            SQL);
        $db->statement('GRANT SELECT, INSERT ON biophlo.course_versions TO biophlo_runtime');
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION biophlo.set_course_publication_state(target uuid, next_state text, release_id uuid, scheduled_at timestamptz, scheduler uuid)
            RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
            DECLARE
                previous text;
                previous_release uuid;
                allowed boolean;
            BEGIN
                SELECT status, current_version_id INTO previous, previous_release FROM biophlo.courses WHERE id = target FOR UPDATE;
                allowed := CASE next_state
                    WHEN 'review' THEN previous IN ('draft', 'scheduled')
                    WHEN 'draft' THEN previous IN ('review', 'scheduled', 'published')
                    WHEN 'scheduled' THEN previous IN ('draft', 'review', 'scheduled')
                    WHEN 'published' THEN previous IN ('draft', 'review', 'scheduled')
                    WHEN 'archived' THEN previous IN ('draft', 'review', 'scheduled', 'published')
                    ELSE FALSE
                END;
                IF NOT coalesce(allowed, FALSE) THEN
                    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Invalid course workflow transition';
                END IF;
                IF next_state = 'published' THEN
                    IF release_id IS NULL OR NOT EXISTS (
                        SELECT 1 FROM biophlo.course_versions v WHERE v.id = release_id AND v.course_id = target
                          AND v.version > coalesce((SELECT old.version FROM biophlo.course_versions old WHERE old.id = previous_release), 0)
                          AND jsonb_typeof(v.snapshot -> 'modules') = 'array'
                          AND jsonb_array_length(v.snapshot -> 'modules') > 0
                    ) THEN
                        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'A valid course release is required';
                    END IF;
                ELSIF release_id IS NOT NULL THEN
                    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'Only publication may select a release';
                END IF;
                UPDATE biophlo.courses
                   SET status = next_state, current_version_id = coalesce(release_id, current_version_id),
                       scheduled_publish_at = scheduled_at, scheduled_by = scheduler, updated_at = statement_timestamp()
                 WHERE id = target;
            END;
            $$;
            REVOKE ALL ON FUNCTION biophlo.set_course_publication_state(uuid, text, uuid, timestamptz, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION biophlo.set_course_publication_state(uuid, text, uuid, timestamptz, uuid) TO biophlo_runtime;
            SQL);
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $db = DB::connection('pgsql_migrations');
        $db->statement('DROP FUNCTION IF EXISTS biophlo.set_course_publication_state(uuid, text, uuid, timestamptz, uuid)');
        $db->statement('ALTER TABLE biophlo.courses DROP CONSTRAINT IF EXISTS course_schedule_valid');
        $schema->table('biophlo.courses', function (Blueprint $table): void {
            $table->dropForeign('courses_release_matches_fk');
            $table->dropForeign(['scheduled_by']);
            $table->dropIndex('courses_due_release_idx');
            $table->dropColumn(['current_version_id', 'scheduled_publish_at', 'scheduled_by']);
        });
        $schema->dropIfExists('biophlo.course_versions');
    }
};
