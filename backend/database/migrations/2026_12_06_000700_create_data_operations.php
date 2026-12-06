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
        $schema->create('biophlo.analytics_events', function (Blueprint $table): void {
            $table->string('event_key', 100)->primary();
            $table->string('type', 16);
            $table->foreignUuid('course_id')->nullable()->constrained('biophlo.courses')->restrictOnDelete();
            $table->foreignUuid('enrollment_id')->nullable()->constrained('biophlo.enrollments')->restrictOnDelete();
            $table->date('day');
            $table->index(['type', 'day', 'course_id']);
            $table->index(['course_id', 'day', 'type']);
        });
        $db->statement("ALTER TABLE biophlo.analytics_events ADD CONSTRAINT analytic_event_valid CHECK ((type = 'acquisition' AND course_id IS NULL AND enrollment_id IS NULL) OR (type IN ('enrollment', 'completion', 'engagement') AND course_id IS NOT NULL AND enrollment_id IS NOT NULL))");
        $schema->create('biophlo.export_jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('requested_by')->constrained('biophlo.users')->restrictOnDelete();
            $table->uuid('request_id');
            $table->string('report_type', 24);
            $table->jsonb('filters');
            $table->string('state', 16)->default('queued');
            $table->integer('row_count')->nullable();
            $table->string('failure_code', 24)->nullable();
            $table->timestampTz('run_after', 6)->useCurrent();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['requested_by', 'request_id']);
            $table->index(['state', 'run_after']);
            $table->index(['requested_by', 'created_at', 'id']);
        });
        $schema->create('biophlo.bulk_jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('requested_by')->constrained('biophlo.users')->restrictOnDelete();
            $table->uuid('request_id');
            $table->string('kind', 16);
            $table->string('state', 16)->default('queued');
            $table->char('input_digest', 64);
            $table->jsonb('input');
            $table->jsonb('result')->nullable();
            $table->timestampTz('run_after', 6)->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['requested_by', 'request_id']);
            $table->index(['state', 'run_after']);
        });
        $schema->create('biophlo.retention_policies', function (Blueprint $table): void {
            $table->string('scope', 24)->primary();
            $table->unsignedInteger('days')->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('biophlo.users')->restrictOnDelete();
        });
        $db->table('biophlo.retention_policies')->insert(['scope' => 'closed_inquiries']);
        $db->statement('GRANT SELECT, INSERT ON biophlo.analytics_events, biophlo.export_jobs, biophlo.bulk_jobs TO biophlo_runtime');
        $db->statement('GRANT UPDATE (state, row_count, failure_code, run_after, expires_at) ON biophlo.export_jobs TO biophlo_runtime');
        $db->statement('GRANT UPDATE (state, input, result, run_after) ON biophlo.bulk_jobs TO biophlo_runtime');
        $db->statement('GRANT SELECT, UPDATE (days, approved_by) ON biophlo.retention_policies TO biophlo_runtime');
        // Runtime cannot directly delete arbitrary customer data. The approved cutoff and hold are rechecked atomically.
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION biophlo.purge_closed_inquiries(actor uuid, cutoff timestamptz)
            RETURNS SETOF uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
            DECLARE retention integer;
            BEGIN
                PERFORM id FROM biophlo.users WHERE id = actor FOR SHARE;
                IF NOT EXISTS (SELECT 1 FROM biophlo.users u JOIN biophlo.user_roles ur ON u.id = ur.user_id
                    JOIN biophlo.roles r ON r.id = ur.role_id WHERE u.id = actor AND u.status = 'active'
                    AND u.email_verified_at IS NOT NULL AND r.key = 'owner') THEN RETURN; END IF;
                SELECT days INTO retention FROM biophlo.retention_policies WHERE scope = 'closed_inquiries'
                    AND approved_by IS NOT NULL FOR SHARE;
                IF retention IS NULL OR retention < 30 OR cutoff IS NULL
                    OR cutoff > statement_timestamp() - make_interval(days => retention) THEN RETURN; END IF;
                RETURN QUERY DELETE FROM biophlo.inquiries i
                    WHERE i.id IN (
                        SELECT j.id FROM biophlo.inquiries j WHERE j.status = 'closed' AND NOT j.legal_hold AND j.closed_at <= cutoff
                        ORDER BY j.closed_at, j.id LIMIT 200 FOR UPDATE SKIP LOCKED
                    )
                    AND i.status = 'closed' AND NOT i.legal_hold AND i.closed_at <= cutoff
                    RETURNING i.id;
            END;
            $$;
            REVOKE ALL ON FUNCTION biophlo.purge_closed_inquiries(uuid, timestamptz) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION biophlo.purge_closed_inquiries(uuid, timestamptz) TO biophlo_runtime;
            SQL);
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        DB::connection($this->connection)->statement('DROP FUNCTION IF EXISTS biophlo.purge_closed_inquiries(uuid, timestamptz)');
        foreach (['retention_policies', 'bulk_jobs', 'export_jobs', 'analytics_events'] as $table) {
            $schema->dropIfExists('biophlo.'.$table);
        }
    }
};
