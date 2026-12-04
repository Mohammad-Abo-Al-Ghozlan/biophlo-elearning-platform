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

        $schema->create('biophlo.badge_definitions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->foreignUuid('course_id')->constrained('biophlo.courses')->restrictOnDelete();
            $table->index('course_id');
            $table->uuid('image_media_id')->index();
            $table->string('criterion_type', 24);
            $table->smallInteger('min_completion_percent')->nullable();
            $table->smallInteger('min_final_score_percent')->nullable();
            $table->boolean('active')->default(false);
            $table->timestampTz('retired_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['name', 'id']);
        });

        $schema->create('biophlo.reward_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->integer('required_badges');
            $table->string('reward_kind', 24);
            $table->uuid('target_id')->index();
            $table->boolean('active')->default(false);
            $table->boolean('repeatable')->default(false);
            $table->timestampTz('retired_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['name', 'id']);
        });

        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.badge_definitions
              ADD CONSTRAINT badge_definitions_name_check CHECK (length(btrim(name)) >= 3),
              ADD CONSTRAINT badge_definitions_criteria_check CHECK (
                (criterion_type = 'manual' AND min_completion_percent IS NULL AND min_final_score_percent IS NULL)
                OR
                (criterion_type = 'course_completion' AND min_completion_percent IS NOT NULL
                  AND min_completion_percent BETWEEN 1 AND 100
                  AND (min_final_score_percent IS NULL OR min_final_score_percent BETWEEN 0 AND 100))
              ),
              ADD CONSTRAINT badge_definitions_retired_check CHECK (retired_at IS NULL OR NOT active)
            SQL);
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.reward_rules
              ADD CONSTRAINT reward_rules_name_check CHECK (length(btrim(name)) >= 3),
              ADD CONSTRAINT reward_rules_threshold_check CHECK (required_badges >= 1),
              ADD CONSTRAINT reward_rules_kind_check CHECK (reward_kind = 'bonus_resource'),
              ADD CONSTRAINT reward_rules_retired_check CHECK (retired_at IS NULL OR NOT active)
            SQL);

        $db->statement('GRANT SELECT, INSERT ON TABLE biophlo.badge_definitions, biophlo.reward_rules TO biophlo_runtime');
        $db->statement('GRANT UPDATE (name, description, course_id, image_media_id, criterion_type, min_completion_percent, min_final_score_percent, active, retired_at, updated_at) ON TABLE biophlo.badge_definitions TO biophlo_runtime');
        $db->statement('GRANT UPDATE (name, description, required_badges, reward_kind, target_id, active, repeatable, retired_at, updated_at) ON TABLE biophlo.reward_rules TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $schema->dropIfExists('biophlo.reward_rules');
        $schema->dropIfExists('biophlo.badge_definitions');
    }
};
