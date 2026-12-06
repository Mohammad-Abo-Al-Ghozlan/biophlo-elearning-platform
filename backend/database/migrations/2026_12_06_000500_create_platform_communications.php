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
        $schema->create('biophlo.discussion_threads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 10);
            $table->foreignUuid('learner_id')->constrained('biophlo.users')->restrictOnDelete();
            $table->foreignUuid('course_id')->nullable()->constrained('biophlo.courses')->restrictOnDelete();
            $table->foreignUuid('assignee_id')->nullable()->constrained('biophlo.users')->restrictOnDelete();
            $table->string('title', 180);
            $table->string('state', 12)->default('open');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['kind', 'course_id', 'state', 'updated_at']);
            $table->index(['kind', 'learner_id', 'updated_at']);
            $table->index(['kind', 'assignee_id', 'updated_at']);
        });
        $db->unprepared(<<<'SQL'
            ALTER TABLE biophlo.discussion_threads ADD CONSTRAINT discussion_thread_valid CHECK (
                (kind = 'qa' AND course_id IS NOT NULL AND assignee_id IS NULL AND state IN ('open', 'archived'))
                OR (kind = 'direct' AND course_id IS NOT NULL AND assignee_id IS NOT NULL AND state IN ('open', 'archived'))
                OR (kind = 'ticket' AND course_id IS NULL AND state IN ('open', 'closed'))
            );
            CREATE UNIQUE INDEX direct_course_participants_unique ON biophlo.discussion_threads (course_id, learner_id, assignee_id) WHERE kind = 'direct';
            SQL);
        $schema->create('biophlo.discussion_posts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('thread_id')->constrained('biophlo.discussion_threads')->restrictOnDelete();
            $table->foreignUuid('author_id')->constrained('biophlo.users')->restrictOnDelete();
            $table->foreignUuid('attachment_id')->nullable()->constrained('biophlo.media')->restrictOnDelete();
            $table->uuid('request_id');
            $table->text('body');
            $table->timestampTz('removed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('edited_at')->nullable();
            $table->unique(['thread_id', 'author_id', 'request_id']);
            $table->index(['thread_id', 'created_at', 'id']);
        });
        $schema->create('biophlo.discussion_reads', function (Blueprint $table): void {
            $table->foreignUuid('thread_id')->constrained('biophlo.discussion_threads')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('biophlo.users')->cascadeOnDelete();
            $table->timestampTz('read_through_at');
            $table->primary(['thread_id', 'user_id']);
        });
        $schema->create('biophlo.discussion_notices', function (Blueprint $table): void {
            $table->foreignUuid('post_id')->primary()->constrained('biophlo.discussion_posts')->restrictOnDelete();
            $table->foreignUuid('recipient_id')->constrained('biophlo.users')->restrictOnDelete();
            $table->string('event', 16);
            $table->timestampTz('processed_at')->nullable();
        });
        $db->statement('CREATE INDEX pending_discussion_notices ON biophlo.discussion_notices (post_id) WHERE processed_at IS NULL');
        $db->statement('GRANT SELECT, INSERT ON biophlo.discussion_threads, biophlo.discussion_posts, biophlo.discussion_reads, biophlo.discussion_notices TO biophlo_runtime');
        $db->statement('GRANT UPDATE (state, assignee_id, updated_at) ON biophlo.discussion_threads TO biophlo_runtime');
        $db->statement('GRANT UPDATE (body, removed_at, edited_at) ON biophlo.discussion_posts TO biophlo_runtime');
        $db->statement('GRANT UPDATE (read_through_at) ON biophlo.discussion_reads TO biophlo_runtime');
        $db->statement('GRANT UPDATE (processed_at) ON biophlo.discussion_notices TO biophlo_runtime');
        foreach (['media' => 'media_purpose_valid', 'upload_intents' => 'intent_purpose_valid'] as $table => $constraint) {
            $db->statement("ALTER TABLE biophlo.{$table} DROP CONSTRAINT {$constraint}");
            $db->statement("ALTER TABLE biophlo.{$table} ADD CONSTRAINT {$constraint} CHECK (purpose IN ('badge_artwork', 'public_image', 'private_document', 'support_document'))");
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $db = DB::connection($this->connection);
        foreach (['media' => 'media_purpose_valid', 'upload_intents' => 'intent_purpose_valid'] as $table => $constraint) {
            $db->statement("ALTER TABLE biophlo.{$table} DROP CONSTRAINT {$constraint}");
            $db->statement("ALTER TABLE biophlo.{$table} ADD CONSTRAINT {$constraint} CHECK (purpose IN ('badge_artwork', 'public_image', 'private_document')) NOT VALID");
        }
        foreach (['discussion_notices', 'discussion_reads', 'discussion_posts', 'discussion_threads'] as $table) {
            $schema->dropIfExists('biophlo.'.$table);
        }
    }
};
