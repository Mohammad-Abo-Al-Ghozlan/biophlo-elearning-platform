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

        $schema->create('biophlo.notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('recipient_id');
            $table->string('event_key', 32);
            $table->string('title', 240);
            $table->text('detail');
            $table->string('action_url', 512)->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('dismissed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['recipient_id', 'created_at', 'id']);
        });
        $schema->create('biophlo.notification_preferences', function (Blueprint $table): void {
            $table->uuid('recipient_id')->primary();
            $table->boolean('course_updates')->default(true);
            $table->boolean('answers_and_messages')->default(true);
            $table->boolean('weekly_digest')->default(false);
        });
        $schema->create('biophlo.notification_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('event_key', 32);
            $table->string('channel', 16);
            $table->string('locale', 35);
            $table->string('title_template', 240);
            $table->text('body_template');
            $table->boolean('enabled')->default(false);
            $table->bigInteger('version')->default(1);
            $table->timestampsTz();
            $table->unique(['event_key', 'channel', 'locale']);
        });

        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.notifications
              ADD CONSTRAINT notifications_event_check CHECK (
                event_key IN ('announcement', 'course_update', 'answer', 'message', 'achievement', 'weekly_digest', 'security_alert')
              ),
              ADD CONSTRAINT notifications_security_retained CHECK (event_key <> 'security_alert' OR dismissed_at IS NULL)
            SQL);
        $db->statement(<<<'SQL'
            ALTER TABLE biophlo.notification_templates
              ADD CONSTRAINT notification_templates_event_check CHECK (
                event_key IN ('announcement', 'course_update', 'answer', 'message', 'achievement', 'weekly_digest')
              ),
              ADD CONSTRAINT notification_templates_channel_check CHECK (channel = 'in_app'),
              ADD CONSTRAINT notification_templates_version_check CHECK (version > 0)
            SQL);
        $db->statement('CREATE INDEX notifications_unread_index ON biophlo.notifications (recipient_id) WHERE read_at IS NULL AND dismissed_at IS NULL');
        $db->statement('GRANT SELECT, INSERT ON TABLE biophlo.notifications, biophlo.notification_preferences, biophlo.notification_templates TO biophlo_runtime');
        $db->statement('GRANT UPDATE (read_at, dismissed_at) ON TABLE biophlo.notifications TO biophlo_runtime');
        $db->statement('GRANT UPDATE (course_updates, answers_and_messages, weekly_digest) ON TABLE biophlo.notification_preferences TO biophlo_runtime');
        $db->statement('GRANT UPDATE (title_template, body_template, enabled, version, updated_at) ON TABLE biophlo.notification_templates TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $schema->dropIfExists('biophlo.notification_templates');
        $schema->dropIfExists('biophlo.notification_preferences');
        $schema->dropIfExists('biophlo.notifications');
    }
};
