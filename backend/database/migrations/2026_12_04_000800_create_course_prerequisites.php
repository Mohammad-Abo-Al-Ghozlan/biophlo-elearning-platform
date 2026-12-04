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

        $schema->create('biophlo.course_prerequisite_revisions', function (Blueprint $table): void {
            $table->uuid('course_id')->primary();
            $table->foreign('course_id', 'prereq_revision_course_fk')->references('id')->on('biophlo.courses')->cascadeOnDelete();
            $table->unsignedBigInteger('version');
        });

        $schema->create('biophlo.course_prerequisites', function (Blueprint $table): void {
            $table->uuid('course_id');
            $table->uuid('prerequisite_course_id');
            $table->primary(['course_id', 'prerequisite_course_id']);
            $table->index('prerequisite_course_id');
            // Unlink explicitly before deleting, so deletion can't silently change requirements.
            $table->foreign('course_id', 'prereq_source_course_fk')->references('id')->on('biophlo.courses')->restrictOnDelete();
            $table->foreign('prerequisite_course_id', 'prereq_target_course_fk')->references('id')->on('biophlo.courses')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });

        $schema->create('biophlo.course_prerequisite_override_events', function (Blueprint $table): void {
            $table->bigIncrements('record_order');
            $table->uuid('id')->unique();
            $table->uuid('course_id');
            $table->uuid('learner_id')->index();
            $table->uuid('actor_id')->index();
            $table->unsignedBigInteger('prerequisites_version');
            $table->string('decision', 8);
            $table->string('reason', 500);
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['course_id', 'learner_id', 'record_order'], 'prereq_override_lookup_idx');
            $table->foreign('course_id', 'prereq_override_course_fk')->references('id')->on('biophlo.courses')->restrictOnDelete();
            $table->foreign('learner_id', 'prereq_override_learner_fk')->references('id')->on('biophlo.users')->restrictOnDelete();
            $table->foreign('actor_id', 'prereq_override_actor_fk')->references('id')->on('biophlo.users')->restrictOnDelete();
        });

        $db->statement('ALTER TABLE biophlo.course_prerequisite_revisions ADD CONSTRAINT prereq_revision_positive CHECK (version > 0)');
        $db->statement('ALTER TABLE biophlo.course_prerequisites ADD CONSTRAINT prereq_no_self_edge CHECK (course_id <> prerequisite_course_id)');
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.course_prerequisite_override_events
              ADD CONSTRAINT prereq_override_decision CHECK (decision IN ('grant', 'revoke')),
              ADD CONSTRAINT prereq_override_version_positive CHECK (prerequisites_version > 0),
              ADD CONSTRAINT prereq_override_reason CHECK (char_length(btrim(reason)) >= 10)
            SQL);

        $db->statement('GRANT SELECT, INSERT, DELETE ON biophlo.course_prerequisites TO biophlo_runtime');
        $db->statement('GRANT SELECT, INSERT ON biophlo.course_prerequisite_revisions TO biophlo_runtime');
        $db->statement('GRANT UPDATE (version) ON biophlo.course_prerequisite_revisions TO biophlo_runtime');
        $db->statement('GRANT SELECT ON biophlo.course_prerequisite_override_events TO biophlo_runtime');
        $db->statement(<<<'SQL'
            GRANT INSERT (id, course_id, learner_id, actor_id, prerequisites_version, decision, reason)
              ON biophlo.course_prerequisite_override_events TO biophlo_runtime
            SQL);
        $db->statement('GRANT USAGE ON SEQUENCE biophlo.course_prerequisite_override_events_record_order_seq TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $schema->dropIfExists('biophlo.course_prerequisite_override_events');
        $schema->dropIfExists('biophlo.course_prerequisites');
        $schema->dropIfExists('biophlo.course_prerequisite_revisions');
    }
};
