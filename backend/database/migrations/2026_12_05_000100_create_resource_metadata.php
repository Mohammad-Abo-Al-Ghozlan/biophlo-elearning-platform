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
        Schema::connection($this->connection)->create('biophlo.resources', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('slug', 64)->unique();
            $table->string('title', 160);
            $table->string('summary', 500)->nullable();
            $table->foreignUuid('course_id')->nullable()->constrained('biophlo.courses')->restrictOnDelete();
            $table->index('course_id');
            $table->uuid('category_id')->nullable();
            $table->string('category_type', 16)->default('categories');
            $table->foreign(['category_id', 'category_type'])->references(['id', 'type'])
                ->on('biophlo.taxonomies')->restrictOnDelete();
            $table->index('category_id');
            $table->string('status', 16)->default('draft');
            $table->string('visibility', 16)->default('private');
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
        });

        DB::connection($this->connection)->statement(<<<'SQL'
            ALTER TABLE biophlo.resources
                ADD CONSTRAINT resources_metadata_check CHECK (
                    slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$' AND btrim(title) <> '' AND category_type = 'categories'
                ),
                ADD CONSTRAINT resources_publication_check CHECK (
                    status IN ('draft', 'published', 'archived') AND visibility IN ('private', 'unlisted', 'public')
                    AND (status <> 'published' OR published_at IS NOT NULL)
                )
            SQL);
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('biophlo.resources');
    }
};
