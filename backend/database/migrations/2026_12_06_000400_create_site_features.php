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
        $schema->create('biophlo.site_settings', function (Blueprint $table): void {
            $table->string('section', 16)->primary();
            $table->jsonb('settings')->default('{}');
        });
        $db->table('biophlo.site_settings')->insert([['section' => 'brand'], ['section' => 'general']]);
        $schema->create('biophlo.content_translations', function (Blueprint $table): void {
            $table->string('key', 120);
            $table->string('locale', 8);
            $table->text('text');
            $table->boolean('approved')->default(false);
            $table->primary(['key', 'locale']);
        });
        $schema->create('biophlo.site_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 16);
            $table->string('title', 180);
            $table->string('state', 16)->default('draft');
            $table->integer('position')->default(0);
            $table->jsonb('body');
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['kind', 'state', 'position', 'id']);
        });
        $db->statement("ALTER TABLE biophlo.site_entries ADD CONSTRAINT site_entry_valid CHECK (kind IN ('videos', 'faqs', 'testimonials') AND state IN ('draft', 'published', 'archived') AND position >= 0)");
        $schema->create('biophlo.inquiries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 16);
            $table->string('name', 120);
            $table->string('email', 254);
            $table->text('message')->nullable();
            $table->string('status', 16)->default('new');
            $table->string('consent_version', 32);
            $table->boolean('legal_hold')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('closed_at')->nullable();
            $table->index(['status', 'closed_at']);
        });
        $db->statement("ALTER TABLE biophlo.inquiries ADD CONSTRAINT inquiry_valid CHECK (kind IN ('contact', 'waitlist') AND status IN ('new', 'reviewing', 'closed') AND (closed_at IS NOT NULL) = (status = 'closed'))");
        $schema->create('biophlo.saved_items', function (Blueprint $table): void {
            $table->foreignUuid('learner_id')->constrained('biophlo.users')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->uuid('item_id');
            $table->timestampTz('saved_at')->useCurrent();
            $table->primary(['learner_id', 'kind', 'item_id']);
            $table->index(['learner_id', 'saved_at']);
        });
        $db->statement("ALTER TABLE biophlo.saved_items ADD CONSTRAINT saved_item_kind_valid CHECK (kind IN ('courses', 'resources', 'past-papers', 'videos'))");
        $db->statement('GRANT SELECT, UPDATE (settings) ON biophlo.site_settings TO biophlo_runtime');
        $db->statement('GRANT SELECT, INSERT, UPDATE ON biophlo.content_translations, biophlo.site_entries TO biophlo_runtime');
        $db->statement('GRANT SELECT, INSERT, UPDATE (status, closed_at, legal_hold) ON biophlo.inquiries TO biophlo_runtime');
        $db->statement('GRANT SELECT, INSERT, DELETE ON biophlo.saved_items TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        foreach (['saved_items', 'inquiries', 'site_entries', 'content_translations', 'site_settings'] as $table) {
            $schema->dropIfExists('biophlo.'.$table);
        }
    }
};
