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
        $schema->create('biophlo.package_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('course_id')->constrained('biophlo.courses')->restrictOnDelete();
            $table->foreignUuid('created_by')->constrained('biophlo.users')->restrictOnDelete();
            $table->char('sha256', 64);
            $table->string('standard', 24);
            $table->string('provider_job_id', 180)->nullable();
            $table->integer('provider_version')->nullable();
            $table->string('state', 16)->default('queued');
            $table->string('failure_code', 32)->nullable();
            $table->integer('failures')->default(0);
            $table->timestampTz('run_after', 6)->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['course_id', 'sha256']);
            $table->unique(['id', 'course_id']);
            $table->index(['state', 'run_after']);
        });
        $db->statement("ALTER TABLE biophlo.package_versions ADD CONSTRAINT package_state_check CHECK (state IN ('queued', 'importing', 'ready', 'failed') AND (state <> 'ready' OR provider_version IS NOT NULL))");
        $schema->create('biophlo.course_runtime_links', function (Blueprint $table): void {
            $table->uuid('course_version_id')->primary();
            $table->uuid('course_id');
            $table->uuid('package_id');
            $table->foreign(['course_version_id', 'course_id'], 'runtime_link_release_fk')->references(['id', 'course_id'])->on('biophlo.course_versions')->restrictOnDelete();
            $table->foreign(['package_id', 'course_id'], 'runtime_link_package_fk')->references(['id', 'course_id'])->on('biophlo.package_versions')->restrictOnDelete();
        });
        $schema->create('biophlo.runtime_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('enrollment_id');
            $table->uuid('course_version_id');
            $table->uuid('course_id');
            $table->uuid('package_id');
            $table->foreign(['enrollment_id', 'course_id'], 'attempt_enrollment_fk')->references(['id', 'course_id'])->on('biophlo.enrollments')->restrictOnDelete();
            $table->foreign(['course_version_id', 'course_id'], 'attempt_release_fk')->references(['id', 'course_id'])->on('biophlo.course_versions')->restrictOnDelete();
            $table->foreign(['package_id', 'course_id'], 'attempt_package_fk')->references(['id', 'course_id'])->on('biophlo.package_versions')->restrictOnDelete();
            $table->uuid('request_id');
            $table->integer('sequence');
            $table->string('completion', 12)->nullable();
            $table->string('success', 12)->nullable();
            $table->decimal('percent', 5, 2)->nullable();
            $table->decimal('score', 5, 2)->nullable();
            $table->integer('seconds')->nullable();
            $table->timestampTz('provider_updated_at', 6)->nullable();
            $table->timestampTz('registered_at')->nullable();
            $table->timestampTz('launched_at')->nullable();
            $table->timestampTz('reconcile_after', 6)->nullable();
            $table->integer('sync_failures')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['enrollment_id', 'sequence']);
            $table->unique(['enrollment_id', 'request_id']);
            $table->index('reconcile_after');
        });
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.runtime_attempts ADD CONSTRAINT attempt_metrics_check CHECK (
                sequence >= 1 AND percent BETWEEN 0 AND 100 AND score BETWEEN 0 AND 100 AND seconds >= 0
                AND completion IN ('completed', 'incomplete') AND success IN ('passed', 'failed')
            )
            SQL);
        $schema->create('biophlo.learning_progress', function (Blueprint $table): void {
            $table->foreignUuid('enrollment_id')->primary()->constrained('biophlo.enrollments')->restrictOnDelete();
            $table->foreignUuid('last_attempt_id')->constrained('biophlo.runtime_attempts')->restrictOnDelete();
            $table->decimal('best_percent', 5, 2)->nullable();
            $table->decimal('best_score', 5, 2)->nullable();
            $table->bigInteger('seconds')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('last_activity_at');
        });
        $schema->create('biophlo.runtime_events', function (Blueprint $table): void {
            $table->char('fingerprint', 64)->primary();
            $table->foreignUuid('attempt_id')->constrained('biophlo.runtime_attempts')->restrictOnDelete();
            $table->timestampTz('received_at')->useCurrent();
            $table->index(['attempt_id', 'received_at']);
        });

        $db->statement('GRANT SELECT, INSERT ON biophlo.package_versions, biophlo.course_runtime_links, biophlo.runtime_attempts, biophlo.learning_progress, biophlo.runtime_events TO biophlo_runtime');
        $db->statement('GRANT UPDATE (provider_job_id, provider_version, state, failure_code, failures, run_after) ON biophlo.package_versions TO biophlo_runtime');
        $db->statement('GRANT UPDATE (package_id) ON biophlo.course_runtime_links TO biophlo_runtime');
        $db->statement('GRANT UPDATE (completion, success, percent, score, seconds, provider_updated_at, registered_at, launched_at, reconcile_after, sync_failures) ON biophlo.runtime_attempts TO biophlo_runtime');
        $db->statement('GRANT UPDATE (last_attempt_id, best_percent, best_score, seconds, completed_at, last_activity_at) ON biophlo.learning_progress TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        foreach (['runtime_events', 'learning_progress', 'runtime_attempts', 'course_runtime_links', 'package_versions'] as $table) {
            $schema->dropIfExists('biophlo.'.$table);
        }
    }
};
