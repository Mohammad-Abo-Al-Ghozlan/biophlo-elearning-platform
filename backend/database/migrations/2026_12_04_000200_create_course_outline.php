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

        $schema->table('biophlo.courses', function (Blueprint $table): void {
            $table->bigInteger('outline_version')->default(0);
        });
        $schema->create('biophlo.course_modules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('course_id')->constrained('biophlo.courses')->cascadeOnDelete();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->integer('position');
            $table->timestampsTz();
        });
        $schema->create('biophlo.course_lessons', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('module_id')->constrained('biophlo.course_modules')->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('type', 16);
            $table->integer('duration_seconds')->nullable();
            $table->boolean('preview_enabled')->default(false);
            $table->integer('position');
            $table->timestampsTz();
        });

        // Defer per-parent uniqueness so a reorder can swap two positions in one transaction.
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.course_modules
              ADD CONSTRAINT course_modules_course_position_unique UNIQUE (course_id, position) DEFERRABLE INITIALLY DEFERRED,
              ADD CONSTRAINT course_modules_position_check CHECK (position BETWEEN 1 AND 50),
              ADD CONSTRAINT course_modules_title_check CHECK (btrim(title) <> '')
            SQL);
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.course_lessons
              ADD CONSTRAINT course_lessons_module_position_unique UNIQUE (module_id, position) DEFERRABLE INITIALLY DEFERRED,
              ADD CONSTRAINT course_lessons_position_check CHECK (position BETWEEN 1 AND 50),
              ADD CONSTRAINT course_lessons_title_check CHECK (btrim(title) <> ''),
              ADD CONSTRAINT course_lessons_type_check CHECK (type IN ('video', 'article', 'quiz', 'assignment')),
              ADD CONSTRAINT course_lessons_duration_check CHECK (duration_seconds >= 0),
              ADD CONSTRAINT course_lessons_preview_position_check CHECK (NOT preview_enabled OR position = 1)
            SQL);
        $db->statement('GRANT UPDATE (outline_version) ON TABLE biophlo.courses TO biophlo_runtime');
        $db->statement('GRANT SELECT, INSERT, DELETE ON TABLE biophlo.course_modules, biophlo.course_lessons TO biophlo_runtime');
        $db->statement('GRANT UPDATE (title, description, position, updated_at) ON TABLE biophlo.course_modules TO biophlo_runtime');
        $db->statement('GRANT UPDATE (title, type, duration_seconds, preview_enabled, position, updated_at) ON TABLE biophlo.course_lessons TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $schema->dropIfExists('biophlo.course_lessons');
        $schema->dropIfExists('biophlo.course_modules');
        $schema->table('biophlo.courses', function (Blueprint $table): void {
            $table->dropColumn('outline_version');
        });
    }
};
