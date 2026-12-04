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

        $schema->create('biophlo.cohorts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->string('status', 16)->default('draft');
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['name', 'id']);
        });
        $schema->create('biophlo.cohort_members', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('cohort_id')->constrained('biophlo.cohorts')->cascadeOnDelete();
            $table->uuid('learner_id')->index();
            $table->timestampTz('joined_at')->useCurrent();
            $table->unique(['cohort_id', 'learner_id']);
        });

        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.cohorts
              ADD CONSTRAINT cohorts_name_check CHECK (btrim(name) <> ''),
              ADD CONSTRAINT cohorts_status_check CHECK (status IN ('draft', 'active', 'archived')),
              ADD CONSTRAINT cohorts_window_check CHECK (starts_at < ends_at)
            SQL);
        $db->statement('GRANT SELECT, INSERT, DELETE ON TABLE biophlo.cohorts, biophlo.cohort_members TO biophlo_runtime');
        $db->statement('GRANT UPDATE (name, description, status, starts_at, ends_at, updated_at) ON TABLE biophlo.cohorts TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $schema->dropIfExists('biophlo.cohort_members');
        $schema->dropIfExists('biophlo.cohorts');
    }
};
