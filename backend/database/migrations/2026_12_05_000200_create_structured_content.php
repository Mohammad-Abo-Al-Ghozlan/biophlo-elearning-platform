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
        $schema->create('biophlo.pages', function (Blueprint $table): void {
            $table->string('slug', 24)->primary();
            $table->string('title', 160)->nullable();
            $table->date('effective_on')->nullable();
            $table->integer('version')->default(0);
            $table->integer('published_version')->nullable();
            $table->jsonb('published_content')->nullable();
            $table->timestampTz('published_at')->nullable();
        });
        $schema->create('biophlo.content_blocks', function (Blueprint $table): void {
            $table->string('page_slug', 24);
            $table->smallInteger('position');
            $table->string('type', 24);
            $table->jsonb('payload');
            $table->primary(['page_slug', 'position']);
            $table->foreign('page_slug')->references('slug')->on('biophlo.pages')->cascadeOnDelete();
        });
        $schema->create('biophlo.menus', function (Blueprint $table): void {
            $table->string('key', 16)->primary();
            $table->jsonb('draft_content')->nullable();
            $table->integer('version')->default(0);
            $table->integer('published_version')->nullable();
            $table->jsonb('published_content')->nullable();
            $table->timestampTz('published_at')->nullable();
        });

        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.pages
                ADD CONSTRAINT pages_slug_check CHECK (slug IN ('home', 'about', 'instructor', 'privacy', 'terms', 'cookies', 'accessibility')),
                ADD CONSTRAINT pages_draft_check CHECK (
                    (version = 0 AND title IS NULL AND effective_on IS NULL)
                    OR (version > 0 AND title IS NOT NULL AND btrim(title) <> ''
                        AND ((effective_on IS NOT NULL) = (slug IN ('privacy', 'terms', 'cookies', 'accessibility'))))
                )
            SQL);
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.content_blocks
                ADD CONSTRAINT content_blocks_type_check CHECK (type IN ('hero', 'profile', 'section', 'legal_section')),
                ADD CONSTRAINT content_blocks_payload_check CHECK (jsonb_typeof(payload) = 'object'),
                ADD CONSTRAINT content_blocks_position_check CHECK (position BETWEEN 1 AND 30)
            SQL);
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.menus
                ADD CONSTRAINT menus_key_check CHECK (key IN ('navigation', 'footer')),
                ADD CONSTRAINT menus_draft_check CHECK (
                    (version = 0 AND draft_content IS NULL)
                    OR (version > 0 AND draft_content IS NOT NULL AND jsonb_typeof(draft_content) = 'object')
                )
            SQL);
        foreach (['pages', 'menus'] as $table) {
            $db->statement(<<<SQL
                ALTER TABLE biophlo.{$table} ADD CONSTRAINT {$table}_publication_check CHECK (
                    (published_version IS NULL AND published_at IS NULL AND published_content IS NULL)
                    OR (published_version IS NOT NULL AND published_version BETWEEN 1 AND version
                        AND published_at IS NOT NULL AND published_content IS NOT NULL AND jsonb_typeof(published_content) = 'object')
                )
                SQL);
        }

        $db->statement('GRANT SELECT, INSERT ON biophlo.pages, biophlo.menus TO biophlo_runtime');
        $db->statement('GRANT UPDATE (title, effective_on, version, published_version, published_content, published_at) ON biophlo.pages TO biophlo_runtime');
        $db->statement('GRANT UPDATE (draft_content, version, published_version, published_content, published_at) ON biophlo.menus TO biophlo_runtime');
        $db->statement('GRANT SELECT, INSERT, DELETE ON biophlo.content_blocks TO biophlo_runtime');

        $db->table('biophlo.permissions')->insert(['key' => 'manage-content']);
        $db->table('biophlo.role_permissions')->insertUsing(['role_id', 'permission_key'],
            $db->table('biophlo.roles')->whereIn('key', ['owner', 'admin'])->select('id')->selectRaw('?', ['manage-content']));
    }

    public function down(): void
    {
        $db = DB::connection($this->connection);
        $db->table('biophlo.role_permissions')->where('permission_key', 'manage-content')->delete();
        $db->table('biophlo.permissions')->where('key', 'manage-content')->delete();
        $schema = Schema::connection($this->connection);
        foreach (['content_blocks', 'pages', 'menus'] as $table) {
            $schema->dropIfExists('biophlo.'.$table);
        }
    }
};
