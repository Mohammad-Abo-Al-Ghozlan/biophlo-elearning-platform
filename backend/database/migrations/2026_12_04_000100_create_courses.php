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

        $schema->create('biophlo.courses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('slug', 64)->unique();
            $table->string('title', 160);
            $table->string('subtitle', 160)->nullable();
            $table->string('short_description', 500)->nullable();
            $table->text('description')->nullable();
            $table->string('locale', 35);
            $table->uuid('instructor_id')->nullable()->index();
            $table->jsonb('objectives')->default('[]');
            $table->jsonb('requirements')->default('[]');
            $table->unsignedInteger('estimated_study_minutes')->nullable();
            $table->text('assessment_strategy')->nullable();
            $table->string('status', 16)->default('draft');
            $table->string('visibility', 16)->default('private');
            $table->timestampTz('enrollment_opens_at')->nullable();
            $table->timestampTz('enrollment_closes_at')->nullable();
            $table->unsignedInteger('seat_limit')->nullable();
            $table->string('meta_title', 60)->nullable();
            $table->string('meta_description', 160)->nullable();
            $table->string('canonical_url', 2048)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['updated_at', 'id']);
        });

        // The composite key keeps a valid taxonomy UUID from being used in the wrong slot.
        $schema->table('biophlo.taxonomies', function (Blueprint $table): void {
            $table->unique(['id', 'type'], 'taxonomies_id_type_unique');
        });
        $schema->create('biophlo.course_taxonomies', function (Blueprint $table): void {
            $table->uuid('course_id');
            $table->uuid('taxonomy_id');
            $table->string('taxonomy_type', 16);
            $table->primary(['course_id', 'taxonomy_type'], 'course_taxonomies_primary');
            $table->index(['taxonomy_id', 'taxonomy_type'], 'course_taxonomies_taxonomy_index');
            $table->foreign('course_id')->references('id')->on('biophlo.courses')->cascadeOnDelete();
            $table->foreign(['taxonomy_id', 'taxonomy_type'], 'course_taxonomies_taxonomy_foreign')
                ->references(['id', 'type'])->on('biophlo.taxonomies')->restrictOnDelete();
        });

        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.courses
              ADD CONSTRAINT courses_slug_check CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
              ADD CONSTRAINT courses_title_check CHECK (btrim(title) <> ''),
              ADD CONSTRAINT courses_status_check CHECK (status IN ('draft', 'review', 'scheduled', 'published', 'archived')),
              ADD CONSTRAINT courses_visibility_check CHECK (visibility IN ('private', 'unlisted', 'public')),
              ADD CONSTRAINT courses_lists_check CHECK (jsonb_typeof(objectives) = 'array' AND jsonb_typeof(requirements) = 'array'),
              ADD CONSTRAINT courses_positive_values_check CHECK (seat_limit > 0 AND estimated_study_minutes > 0),
              ADD CONSTRAINT courses_enrollment_window_check CHECK (enrollment_opens_at < enrollment_closes_at)
            SQL);

        $db->statement('GRANT SELECT, DELETE ON TABLE biophlo.courses TO biophlo_runtime');
        $db->statement(<<<'SQL'
            GRANT INSERT (id, created_at, slug, title, subtitle, short_description, description, locale,
                instructor_id, objectives, requirements, estimated_study_minutes, assessment_strategy, visibility,
                enrollment_opens_at, enrollment_closes_at, seat_limit, meta_title, meta_description, canonical_url, updated_at),
              UPDATE (slug, title, subtitle, short_description, description, locale, instructor_id, objectives, requirements,
                estimated_study_minutes, assessment_strategy, visibility, enrollment_opens_at, enrollment_closes_at,
                seat_limit, meta_title, meta_description, canonical_url, updated_at)
              ON TABLE biophlo.courses TO biophlo_runtime
            SQL);
        $db->statement('GRANT SELECT, INSERT, DELETE ON TABLE biophlo.course_taxonomies TO biophlo_runtime');
        $db->statement('GRANT UPDATE (taxonomy_id) ON TABLE biophlo.course_taxonomies TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $schema->dropIfExists('biophlo.course_taxonomies');
        $schema->dropIfExists('biophlo.courses');
        $schema->table('biophlo.taxonomies', function (Blueprint $table): void {
            $table->dropUnique('taxonomies_id_type_unique');
        });
    }
};
