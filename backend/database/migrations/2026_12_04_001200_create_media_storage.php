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
        $schema->create('biophlo.upload_intents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('actor_id')->constrained('biophlo.users')->restrictOnDelete();
            $table->string('purpose', 24);
            $table->string('mime_type', 32);
            $table->unsignedInteger('size_bytes');
            $table->string('status', 12)->default('pending');
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('created_at')->useCurrent();
        });
        $schema->create('biophlo.media', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreign('id', 'media_upload_intent_fk')->references('id')->on('biophlo.upload_intents')->restrictOnDelete();
            $table->foreignUuid('owner_id')->index()->constrained('biophlo.users')->restrictOnDelete();
            $table->string('purpose', 24);
            $table->string('visibility', 8);
            $table->string('status', 12);
            $table->string('object_key', 160)->unique();
            $table->string('filename', 100);
            $table->string('mime_type', 32);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->timestampTz('created_at')->useCurrent();
        });
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.upload_intents
              ADD CONSTRAINT intent_status_valid CHECK (status IN ('pending', 'used', 'rejected')),
              ADD CONSTRAINT intent_purpose_valid CHECK (purpose IN ('badge_artwork', 'public_image', 'private_document')),
              ADD CONSTRAINT intent_size_valid CHECK (size_bytes BETWEEN 1 AND 10485760)
            SQL);
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.media
              ADD CONSTRAINT media_status_valid CHECK (status IN ('ready', 'quarantined', 'rejected')),
              ADD CONSTRAINT media_purpose_valid CHECK (purpose IN ('badge_artwork', 'public_image', 'private_document')),
              ADD CONSTRAINT media_visibility_valid CHECK (visibility IN ('private', 'public') AND (visibility <> 'public' OR purpose = 'public_image')),
              ADD CONSTRAINT media_size_valid CHECK (size_bytes BETWEEN 1 AND 10485760)
            SQL);
        $db->statement('GRANT SELECT, INSERT ON biophlo.upload_intents, biophlo.media TO biophlo_runtime');
        $db->statement('GRANT UPDATE (status) ON biophlo.upload_intents TO biophlo_runtime');
        $db->statement('GRANT UPDATE (status) ON biophlo.media TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $schema->dropIfExists('biophlo.media');
        $schema->dropIfExists('biophlo.upload_intents');
    }
};
