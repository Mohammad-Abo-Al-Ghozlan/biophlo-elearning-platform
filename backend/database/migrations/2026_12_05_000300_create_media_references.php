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
        $schema->table('biophlo.media', function (Blueprint $table): void {
            $table->string('alt_text', 240)->nullable();
            $table->jsonb('tags')->default('[]');
            $table->timestampTz('archived_at')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->index(['created_at', 'id'], 'media_library_order_idx');
        });
        foreach (['courses', 'course_versions'] as $consumer) {
            $schema->table('biophlo.'.$consumer, function (Blueprint $table): void {
                $table->foreignUuid('cover_media_id')->nullable()->constrained('biophlo.media')->restrictOnDelete();
                $table->index('cover_media_id');
            });
        }
        $schema->create('biophlo.media_references', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('media_id')->constrained('biophlo.media')->restrictOnDelete();
            $table->index('media_id');
            foreach (['badge_definition' => 'badge_definitions', 'course' => 'courses', 'course_version' => 'course_versions'] as $target => $tableName) {
                $table->foreignUuid($target.'_id')->nullable()->unique()->constrained('biophlo.'.$tableName)->cascadeOnDelete();
            }
        });

        $db->statement("ALTER TABLE biophlo.media ADD CONSTRAINT media_tags_check CHECK (jsonb_typeof(tags) = 'array' AND jsonb_array_length(tags) <= 20)");
        $db->statement('ALTER TABLE biophlo.media_references ADD CONSTRAINT media_reference_target_check CHECK (num_nonnulls(badge_definition_id, course_id, course_version_id) = 1)');
        $db->statement(<<<'SQL'
            INSERT INTO biophlo.media_references (media_id, badge_definition_id)
            SELECT media.id, badge.id FROM biophlo.badge_definitions badge
            JOIN biophlo.media media ON media.id = badge.image_media_id
            SQL);

        $db->unprepared(<<<'SQL'
            CREATE FUNCTION biophlo.require_available_media_reference() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
            DECLARE asset biophlo.media%ROWTYPE;
            BEGIN
                SELECT * INTO asset FROM biophlo.media WHERE id = NEW.media_id FOR SHARE;
                IF NOT FOUND OR asset.status <> 'ready' OR asset.archived_at IS NOT NULL OR asset.deleted_at IS NOT NULL
                    OR (NEW.badge_definition_id IS NOT NULL AND asset.purpose <> 'badge_artwork')
                    OR (NEW.badge_definition_id IS NULL AND (asset.purpose <> 'public_image' OR asset.visibility <> 'public')) THEN
                    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'The media asset is unavailable for this reference';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER media_reference_availability BEFORE INSERT OR UPDATE ON biophlo.media_references
                FOR EACH ROW EXECUTE FUNCTION biophlo.require_available_media_reference();

            CREATE FUNCTION biophlo.sync_media_reference() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
            BEGIN
                IF TG_TABLE_NAME = 'badge_definitions' THEN
                    -- Legacy badge rows can point to artwork imported outside C04.
                    IF EXISTS (SELECT 1 FROM biophlo.media WHERE id = NEW.image_media_id) THEN
                        INSERT INTO biophlo.media_references (media_id, badge_definition_id) VALUES (NEW.image_media_id, NEW.id)
                        ON CONFLICT (badge_definition_id) DO UPDATE SET media_id = EXCLUDED.media_id;
                    ELSE
                        DELETE FROM biophlo.media_references WHERE badge_definition_id = NEW.id;
                    END IF;
                ELSIF TG_TABLE_NAME = 'courses' THEN
                    IF NEW.cover_media_id IS NULL THEN
                        DELETE FROM biophlo.media_references WHERE course_id = NEW.id;
                    ELSE
                        INSERT INTO biophlo.media_references (media_id, course_id) VALUES (NEW.cover_media_id, NEW.id)
                        ON CONFLICT (course_id) DO UPDATE SET media_id = EXCLUDED.media_id;
                    END IF;
                ELSIF NEW.cover_media_id IS NOT NULL THEN
                    INSERT INTO biophlo.media_references (media_id, course_version_id) VALUES (NEW.cover_media_id, NEW.id);
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER badge_artwork_reference AFTER INSERT OR UPDATE OF image_media_id ON biophlo.badge_definitions
                FOR EACH ROW EXECUTE FUNCTION biophlo.sync_media_reference();
            CREATE TRIGGER course_cover_reference AFTER INSERT OR UPDATE OF cover_media_id ON biophlo.courses
                FOR EACH ROW EXECUTE FUNCTION biophlo.sync_media_reference();
            CREATE TRIGGER course_version_cover_reference AFTER INSERT ON biophlo.course_versions
                FOR EACH ROW EXECUTE FUNCTION biophlo.sync_media_reference();

            REVOKE ALL ON FUNCTION biophlo.sync_media_reference() FROM PUBLIC;
            REVOKE ALL ON FUNCTION biophlo.require_available_media_reference() FROM PUBLIC;
            SQL);

        $db->statement('GRANT UPDATE (alt_text, tags, archived_at, deleted_at), DELETE ON biophlo.media TO biophlo_runtime');
        $db->statement('GRANT SELECT ON biophlo.media_references TO biophlo_runtime');
        $db->statement('GRANT INSERT (cover_media_id), UPDATE (cover_media_id) ON biophlo.courses TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $db = DB::connection($this->connection);
        $db->statement('REVOKE DELETE ON biophlo.media FROM biophlo_runtime');
        $db->statement('DROP TRIGGER IF EXISTS badge_artwork_reference ON biophlo.badge_definitions');
        $db->statement('DROP TRIGGER IF EXISTS course_cover_reference ON biophlo.courses');
        $db->statement('DROP TRIGGER IF EXISTS course_version_cover_reference ON biophlo.course_versions');
        $schema->dropIfExists('biophlo.media_references');
        $db->statement('DROP FUNCTION biophlo.sync_media_reference()');
        $db->statement('DROP FUNCTION biophlo.require_available_media_reference()');
        foreach (['courses', 'course_versions'] as $consumer) {
            $schema->table('biophlo.'.$consumer, function (Blueprint $table): void {
                $table->dropForeign(['cover_media_id']);
                $table->dropColumn('cover_media_id');
            });
        }
        $db->statement('ALTER TABLE biophlo.media DROP CONSTRAINT media_tags_check');
        $schema->table('biophlo.media', function (Blueprint $table): void {
            $table->dropIndex('media_library_order_idx');
            $table->dropColumn(['alt_text', 'tags', 'archived_at', 'deleted_at']);
        });
    }
};
