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
        $schema->create('biophlo.enrollments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('learner_id')->constrained('biophlo.users')->restrictOnDelete();
            $table->foreignUuid('course_id')->constrained('biophlo.courses')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['learner_id', 'course_id']);
            $table->unique(['id', 'course_id']);
            $table->index(['course_id', 'created_at']);
        });
        $schema->create('biophlo.access_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('enrollment_id')->constrained('biophlo.enrollments')->restrictOnDelete();
            $table->foreignUuid('issued_by')->constrained('biophlo.users')->restrictOnDelete();
            $table->string('source', 16);
            $table->uuid('request_id');
            $table->string('reason', 32);
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['issued_by', 'source', 'request_id']);
            $table->index(['enrollment_id', 'revoked_at', 'starts_at', 'ends_at'], 'access_grants_window_idx');
        });
        $db->statement("ALTER TABLE biophlo.access_grants ADD CONSTRAINT access_grants_valid CHECK (source IN ('manual', 'reward') AND (ends_at IS NULL OR ends_at > starts_at))");
        $schema->create('biophlo.course_previews', function (Blueprint $table): void {
            $table->foreignUuid('course_version_id')->primary()->constrained('biophlo.course_versions')->restrictOnDelete();
            $table->foreignUuid('media_id')->constrained('biophlo.media')->restrictOnDelete();
            $table->foreignUuid('configured_by')->constrained('biophlo.users')->restrictOnDelete();
        });
        $db->statement('GRANT SELECT, INSERT ON biophlo.enrollments, biophlo.access_grants, biophlo.course_previews TO biophlo_runtime');
        $db->statement('GRANT UPDATE (revoked_at) ON biophlo.access_grants TO biophlo_runtime');
        $db->statement('GRANT UPDATE (media_id, configured_by), DELETE ON biophlo.course_previews TO biophlo_runtime');
        // The identity used in learner read models cannot be reassigned through a grant change.
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        foreach (['course_previews', 'access_grants', 'enrollments'] as $table) {
            $schema->dropIfExists('biophlo.'.$table);
        }
    }
};
