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
        $schema->table('biophlo.badge_definitions', function (Blueprint $table): void {
            $table->integer('revision')->default(1);
        });
        $db->statement('ALTER TABLE biophlo.reward_rules DROP CONSTRAINT reward_rules_kind_check');
        $db->statement("ALTER TABLE biophlo.reward_rules ADD CONSTRAINT reward_rules_kind_check CHECK (reward_kind IN ('bonus_resource', 'free_course'))");
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION biophlo.bump_badge_revision() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF ROW(NEW.course_id, NEW.criterion_type, NEW.min_completion_percent, NEW.min_final_score_percent)
                  IS DISTINCT FROM ROW(OLD.course_id, OLD.criterion_type, OLD.min_completion_percent, OLD.min_final_score_percent)
                THEN NEW.revision := OLD.revision + 1;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER badge_criteria_revision BEFORE UPDATE ON biophlo.badge_definitions
            FOR EACH ROW EXECUTE FUNCTION biophlo.bump_badge_revision();
            SQL);
        $schema->create('biophlo.badge_awards', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('badge_id')->constrained('biophlo.badge_definitions')->restrictOnDelete();
            $table->foreignUuid('learner_id')->constrained('biophlo.users')->restrictOnDelete();
            $table->foreignUuid('awarded_by')->nullable()->constrained('biophlo.users')->restrictOnDelete();
            $table->foreignUuid('course_version_id')->nullable()->constrained('biophlo.course_versions')->restrictOnDelete();
            $table->uuid('request_id')->nullable();
            $table->integer('definition_revision');
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->uuid('image_media_id');
            $table->string('reason', 500)->nullable();
            $table->timestampTz('earned_at')->useCurrent();
            $table->timestampTz('revoked_at')->nullable();
            $table->unique(['learner_id', 'badge_id', 'definition_revision'], 'badge_awards_earned_rule');
            $table->unique(['awarded_by', 'request_id']);
            $table->index(['learner_id', 'revoked_at', 'earned_at']);
        });
        $schema->create('biophlo.reward_redemptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('learner_id')->constrained('biophlo.users')->restrictOnDelete();
            $table->foreignUuid('rule_id')->constrained('biophlo.reward_rules')->restrictOnDelete();
            $table->foreignUuid('grant_id')->nullable()->constrained('biophlo.access_grants')->restrictOnDelete();
            $table->uuid('request_id');
            $table->integer('sequence');
            $table->integer('badge_threshold');
            $table->string('kind', 24);
            $table->uuid('target_id');
            $table->timestampTz('redeemed_at')->useCurrent();
            $table->unique(['learner_id', 'request_id']);
            $table->unique(['learner_id', 'rule_id', 'sequence'], 'redemption_sequence_unique');
        });
        $db->statement('GRANT SELECT, INSERT ON biophlo.badge_awards, biophlo.reward_redemptions TO biophlo_runtime');
        $db->statement('GRANT UPDATE (revoked_at) ON biophlo.badge_awards TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $db = DB::connection($this->connection);
        $schema->dropIfExists('biophlo.reward_redemptions');
        $schema->dropIfExists('biophlo.badge_awards');
        $db->statement('DROP TRIGGER IF EXISTS badge_criteria_revision ON biophlo.badge_definitions');
        $db->statement('DROP FUNCTION IF EXISTS biophlo.bump_badge_revision()');
        $schema->table('biophlo.badge_definitions', fn (Blueprint $table) => $table->dropColumn('revision'));
        $db->statement('ALTER TABLE biophlo.reward_rules DROP CONSTRAINT reward_rules_kind_check');
        // Preserve reward configuration on rollback; only legacy kinds may be edited by the old app.
        $db->statement("ALTER TABLE biophlo.reward_rules ADD CONSTRAINT reward_rules_kind_check CHECK (reward_kind = 'bonus_resource') NOT VALID");
    }
};
