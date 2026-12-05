<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'pgsql_migrations';

    private const TAXONOMIES = ['subject' => 'subjects', 'level' => 'levels', 'curriculum' => 'curricula'];

    private const REFERENCES = ['resource_id', 'question_paper_id', 'mark_scheme_paper_id'];

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        $db = DB::connection($this->connection);
        $schema->table('biophlo.resources', function (Blueprint $table): void {
            $table->string('type', 24)->default('study_guide');
            $table->text('body')->nullable();
            $table->string('author', 120)->nullable();
            $table->string('license', 120)->nullable();
            $table->string('file_label', 160)->nullable();
            $table->uuid('access_revision')->default(DB::raw('gen_random_uuid()'));
            $this->media($table, 'asset_media_id');
            $this->taxonomies($table, self::TAXONOMIES);
            $table->index(['status', 'visibility', 'published_at', 'id'], 'resources_public_idx');
        });
        $schema->create('biophlo.papers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('slug', 64)->unique();
            $table->string('title', 160);
            $table->string('summary', 500)->nullable();
            $table->smallInteger('year')->nullable();
            $table->string('session', 40)->nullable();
            $table->string('paper_code', 40)->nullable();
            $table->smallInteger('marks')->nullable();
            $table->string('paper_label', 160)->nullable();
            $table->string('mark_scheme_label', 160)->nullable();
            $table->uuid('access_revision')->default(DB::raw('gen_random_uuid()'));
            $this->media($table, 'paper_media_id');
            $this->media($table, 'mark_scheme_media_id');
            $this->taxonomies($table, self::TAXONOMIES + ['exam_board' => 'exam-boards']);
            $table->string('status', 16)->default('draft');
            $table->string('visibility', 16)->default('private');
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'visibility', 'year', 'id'], 'papers_public_idx');
        });

        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.resources ADD CONSTRAINT resources_library_check CHECK (
                type IN ('study_guide', 'worksheet', 'diagram_pack', 'revision_notes', 'checklist', 'guided_notes')
                AND subject_type = 'subjects' AND level_type = 'levels' AND curriculum_type = 'curricula'
            )
            SQL);
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.papers ADD CONSTRAINT papers_library_check CHECK (
                slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$' AND btrim(title) <> ''
                AND year BETWEEN 1900 AND 2100 AND marks BETWEEN 1 AND 1000
                AND paper_media_id <> mark_scheme_media_id
                AND subject_type = 'subjects' AND level_type = 'levels' AND curriculum_type = 'curricula' AND exam_board_type = 'exam-boards'
                AND status IN ('draft', 'published', 'archived') AND visibility IN ('private', 'unlisted', 'public')
                AND (status <> 'published' OR (published_at IS NOT NULL AND paper_media_id IS NOT NULL
                    AND paper_label IS NOT NULL AND btrim(paper_label) <> '' AND exam_board_id IS NOT NULL
                    AND subject_id IS NOT NULL AND level_id IS NOT NULL AND year IS NOT NULL
                    AND session IS NOT NULL AND btrim(session) <> '' AND paper_code IS NOT NULL AND btrim(paper_code) <> ''
                    AND (mark_scheme_media_id IS NULL OR (mark_scheme_label IS NOT NULL AND btrim(mark_scheme_label) <> ''))))
            )
            SQL);

        $schema->table('biophlo.media_references', function (Blueprint $table): void {
            $table->foreignUuid('resource_id')->nullable()->unique()->constrained('biophlo.resources')->cascadeOnDelete();
            foreach (['question_paper_id', 'mark_scheme_paper_id'] as $field) {
                $table->foreignUuid($field)->nullable()->unique()->constrained('biophlo.papers')->cascadeOnDelete();
            }
        });
        $this->referenceGuard($db, true);
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION biophlo.sync_library_media() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
            BEGIN
                IF TG_TABLE_NAME = 'resources' THEN
                    DELETE FROM biophlo.media_references WHERE resource_id = NEW.id AND media_id IS DISTINCT FROM NEW.asset_media_id;
                    IF NEW.asset_media_id IS NOT NULL THEN
                        INSERT INTO biophlo.media_references (media_id, resource_id) VALUES (NEW.asset_media_id, NEW.id)
                        ON CONFLICT (resource_id) DO NOTHING;
                    END IF;
                ELSE
                    DELETE FROM biophlo.media_references
                    WHERE (question_paper_id = NEW.id AND media_id IS DISTINCT FROM NEW.paper_media_id)
                       OR (mark_scheme_paper_id = NEW.id AND media_id IS DISTINCT FROM NEW.mark_scheme_media_id);
                    IF NEW.paper_media_id IS NOT NULL THEN
                        INSERT INTO biophlo.media_references (media_id, question_paper_id) VALUES (NEW.paper_media_id, NEW.id)
                        ON CONFLICT (question_paper_id) DO NOTHING;
                    END IF;
                    IF NEW.mark_scheme_media_id IS NOT NULL THEN
                        INSERT INTO biophlo.media_references (media_id, mark_scheme_paper_id) VALUES (NEW.mark_scheme_media_id, NEW.id)
                        ON CONFLICT (mark_scheme_paper_id) DO NOTHING;
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER resource_file_reference AFTER INSERT OR UPDATE OF asset_media_id ON biophlo.resources
                FOR EACH ROW EXECUTE FUNCTION biophlo.sync_library_media();
            CREATE TRIGGER paper_file_references AFTER INSERT OR UPDATE OF paper_media_id, mark_scheme_media_id ON biophlo.papers
                FOR EACH ROW EXECUTE FUNCTION biophlo.sync_library_media();
            REVOKE ALL ON FUNCTION biophlo.sync_library_media() FROM PUBLIC;
            SQL);

        $db->statement('GRANT SELECT, INSERT, DELETE ON biophlo.resources, biophlo.papers TO biophlo_runtime');
        $db->statement(<<<'SQL'
            GRANT UPDATE (slug, title, summary, body, author, license, type, course_id, category_id, subject_id, level_id,
                          curriculum_id, asset_media_id, file_label, access_revision, status, visibility, published_at, updated_at)
            ON biophlo.resources TO biophlo_runtime
            SQL);
        $db->statement(<<<'SQL'
            GRANT UPDATE (slug, title, summary, year, session, paper_code, marks, subject_id, level_id, curriculum_id, exam_board_id,
                          paper_media_id, paper_label, mark_scheme_media_id, mark_scheme_label, access_revision, status, visibility, published_at, updated_at)
            ON biophlo.papers TO biophlo_runtime
            SQL);
        $db->table('biophlo.permissions')->insert(['key' => 'manage-library']);
        $db->table('biophlo.role_permissions')->insertUsing(['role_id', 'permission_key'],
            $db->table('biophlo.roles')->whereIn('key', ['owner', 'admin'])->select('id')->selectRaw('?', ['manage-library']));
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $db = DB::connection($this->connection);
        $db->table('biophlo.role_permissions')->where('permission_key', 'manage-library')->delete();
        $db->table('biophlo.permissions')->where('key', 'manage-library')->delete();
        $db->statement('DROP TRIGGER resource_file_reference ON biophlo.resources');
        $db->statement('DROP TRIGGER paper_file_references ON biophlo.papers');
        $db->statement('DROP FUNCTION biophlo.sync_library_media()');
        $db->statement('DELETE FROM biophlo.media_references WHERE num_nonnulls(resource_id, question_paper_id, mark_scheme_paper_id) > 0');
        $this->referenceGuard($db, false);
        $schema->table('biophlo.media_references', fn (Blueprint $table) => $table->dropColumn(self::REFERENCES));
        $schema->dropIfExists('biophlo.papers');
        $db->statement('REVOKE ALL ON biophlo.resources FROM biophlo_runtime');
        $db->statement('REVOKE UPDATE (slug, title, summary, course_id, category_id, status, visibility, published_at, updated_at) ON biophlo.resources FROM biophlo_runtime');
        $db->statement('ALTER TABLE biophlo.resources DROP CONSTRAINT resources_library_check');
        $schema->table('biophlo.resources', function (Blueprint $table): void {
            $table->dropIndex('resources_public_idx');
            $table->dropColumn(['type', 'body', 'author', 'license', 'file_label', 'asset_media_id', 'access_revision', 'subject_id', 'subject_type', 'level_id', 'level_type', 'curriculum_id', 'curriculum_type']);
        });
    }

    /** @param array<string, string> $types */
    private function taxonomies(Blueprint $table, array $types): void
    {
        foreach ($types as $key => $type) {
            $table->uuid($key.'_id')->nullable()->index();
            $table->string($key.'_type', 16)->default($type);
            $table->foreign([$key.'_id', $key.'_type'])->references(['id', 'type'])->on('biophlo.taxonomies')->restrictOnDelete();
        }
    }

    private function media(Blueprint $table, string $field): void
    {
        $table->foreignUuid($field)->nullable()->constrained('biophlo.media')->restrictOnDelete();
        $table->index($field);
    }

    private function referenceGuard(Connection $db, bool $library): void
    {
        $targets = 'badge_definition_id, course_id, course_version_id'.($library ? ', resource_id, question_paper_id, mark_scheme_paper_id' : '');
        $document = $library ? 'num_nonnulls(NEW.resource_id, NEW.question_paper_id, NEW.mark_scheme_paper_id) > 0' : 'FALSE';
        $db->statement("ALTER TABLE biophlo.media_references DROP CONSTRAINT media_reference_target_check, ADD CONSTRAINT media_reference_target_check CHECK (num_nonnulls({$targets}) = 1)");
        $db->unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION biophlo.require_available_media_reference() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS \$\$
            DECLARE asset biophlo.media%ROWTYPE;
            BEGIN
                SELECT * INTO asset FROM biophlo.media WHERE id = NEW.media_id FOR SHARE;
                IF NOT FOUND OR asset.status <> 'ready' OR asset.archived_at IS NOT NULL OR asset.deleted_at IS NOT NULL
                    OR (CASE WHEN NEW.badge_definition_id IS NOT NULL THEN asset.purpose <> 'badge_artwork'
                            WHEN {$document} THEN (asset.purpose <> 'private_document' OR asset.visibility <> 'private' OR asset.mime_type <> 'application/pdf')
                            ELSE (asset.purpose <> 'public_image' OR asset.visibility <> 'public') END) THEN
                    RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'The media asset is unavailable for this reference';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            SQL);
    }
};
