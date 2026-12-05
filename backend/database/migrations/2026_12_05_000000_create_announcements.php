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
        $schema = Schema::connection($this->connection);
        $db = DB::connection($this->connection);
        $schema->create('biophlo.announcements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('author_id')->constrained('biophlo.users')->restrictOnDelete();
            $table->foreignUuid('course_id')->nullable()->constrained('biophlo.courses')->restrictOnDelete();
            $table->string('title', 160);
            $table->string('excerpt', 500)->nullable();
            $table->text('body');
            $table->string('category', 24);
            $table->boolean('is_important')->default(false);
            $table->string('audience_type', 16);
            $table->string('status', 16)->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->timestampTz('publish_at')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->foreignUuid('scheduled_by')->nullable()->constrained('biophlo.users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['status', 'publish_at', 'id'], 'announcements_due_idx');
            $table->index(['status', 'published_at', 'id'], 'announcements_feed_idx');
            $table->index('course_id');
        });
        $schema->create('biophlo.announcement_cohorts', function (Blueprint $table): void {
            $table->foreignUuid('announcement_id')->constrained('biophlo.announcements')->cascadeOnDelete();
            $table->foreignUuid('cohort_id')->constrained('biophlo.cohorts')->restrictOnDelete();
            $table->primary(['announcement_id', 'cohort_id']);
            $table->index('cohort_id');
        });
        $schema->create('biophlo.course_announcement_cohorts', function (Blueprint $table): void {
            $table->foreignUuid('course_id')->constrained('biophlo.courses')->cascadeOnDelete();
            $table->foreignUuid('cohort_id')->constrained('biophlo.cohorts')->restrictOnDelete();
            $table->primary(['course_id', 'cohort_id']);
            $table->index('cohort_id');
        });
        $schema->create('biophlo.announcement_reads', function (Blueprint $table): void {
            $table->foreignUuid('announcement_id')->constrained('biophlo.announcements')->cascadeOnDelete();
            $table->foreignUuid('learner_id')->constrained('biophlo.users')->cascadeOnDelete();
            $table->timestampTz('read_at');
            $table->primary(['announcement_id', 'learner_id']);
            $table->index('learner_id');
        });

        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.announcements
                ADD CONSTRAINT announcements_audience_check CHECK (
                    (audience_type = 'course' AND course_id IS NOT NULL)
                    OR (audience_type = 'cohort' AND course_id IS NULL)
                ),
                ADD CONSTRAINT announcements_content_check CHECK (
                    btrim(title) <> '' AND btrim(body) <> '' AND char_length(body) <= 20000
                    AND category IN ('course_update', 'live_session', 'community', 'platform') AND version > 0
                ),
                ADD CONSTRAINT announcements_state_check CHECK (
                    (status = 'draft' AND publish_at IS NULL AND scheduled_by IS NULL AND published_at IS NULL)
                    OR (status = 'scheduled' AND publish_at IS NOT NULL AND scheduled_by IS NOT NULL AND published_at IS NULL)
                    OR (status = 'published' AND publish_at IS NULL AND scheduled_by IS NULL AND published_at IS NOT NULL)
                ),
                ADD CONSTRAINT announcements_expiry_check CHECK (expires_at > coalesce(publish_at, published_at))
            SQL);
        $db->statement('GRANT SELECT, INSERT, DELETE ON biophlo.announcements TO biophlo_runtime');
        $db->statement(<<<'SQL'
            GRANT UPDATE (course_id, title, excerpt, body, category, is_important, audience_type,
                          status, version, publish_at, published_at, expires_at, scheduled_by, updated_at)
                ON biophlo.announcements TO biophlo_runtime
            SQL);
        $db->statement('GRANT SELECT, INSERT, DELETE ON biophlo.announcement_cohorts, biophlo.course_announcement_cohorts, biophlo.announcement_reads TO biophlo_runtime');

        foreach (['manage-announcements' => ['owner', 'admin'], 'manage-assigned-announcements' => ['instructor']] as $permission => $roles) {
            $db->table('biophlo.permissions')->insert(['key' => $permission]);
            $db->table('biophlo.role_permissions')->insertUsing(['role_id', 'permission_key'],
                $db->table('biophlo.roles')->whereIn('key', $roles)->select('id')->selectRaw('?', [$permission]));
        }
    }

    public function down(): void
    {
        $db = DB::connection($this->connection);
        $keys = ['manage-announcements', 'manage-assigned-announcements'];
        $db->table('biophlo.role_permissions')->whereIn('permission_key', $keys)->delete();
        $db->table('biophlo.permissions')->whereIn('key', $keys)->delete();
        $schema = Schema::connection($this->connection);
        foreach (['announcement_reads', 'course_announcement_cohorts', 'announcement_cohorts', 'announcements'] as $table) {
            $schema->dropIfExists('biophlo.'.$table);
        }
    }
};
