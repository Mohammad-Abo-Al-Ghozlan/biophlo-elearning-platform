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
        Schema::connection('pgsql_migrations')->create('biophlo.taxonomies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type', 16);
            $table->string('name', 120);
            $table->string('slug', 64);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['type', 'slug'], 'taxonomies_type_slug_unique');
            $table->index(['type', 'sort_order', 'slug'], 'taxonomies_listing_index');
        });

        $db = DB::connection('pgsql_migrations');
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.taxonomies
              ADD CONSTRAINT taxonomies_type_check CHECK (type IN ('subjects', 'categories', 'curricula', 'exam-boards', 'grades', 'levels')),
              ADD CONSTRAINT taxonomies_name_check CHECK (btrim(name) <> '' AND name !~ '[[:cntrl:]<>]'),
              ADD CONSTRAINT taxonomies_slug_check CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
              ADD CONSTRAINT taxonomies_sort_order_check CHECK (sort_order BETWEEN 0 AND 999999)
            SQL);
        $db->statement('GRANT SELECT, INSERT, DELETE ON TABLE biophlo.taxonomies TO biophlo_runtime');
        $db->statement('GRANT UPDATE (name, slug, sort_order, is_active, updated_at) ON TABLE biophlo.taxonomies TO biophlo_runtime');
    }

    public function down(): void
    {
        Schema::connection('pgsql_migrations')->dropIfExists('biophlo.taxonomies');
    }
};
