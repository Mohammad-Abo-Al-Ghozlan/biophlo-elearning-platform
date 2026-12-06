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
        $schema->create('biophlo.mail_outbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('dedupe_key', 64)->unique();
            $table->char('recipient_key', 64)->index();
            $table->string('kind', 24);
            $table->text('encrypted_content')->nullable();
            $table->string('provider_id', 80)->nullable()->unique();
            $table->string('state', 16)->default('pending');
            $table->integer('attempts')->default(0);
            $table->timestampTz('expires_at');
            $table->timestampTz('run_after', 6)->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['state', 'run_after']);
        });
        $schema->create('biophlo.delivery_events', function (Blueprint $table): void {
            $table->string('id', 128)->primary();
            $table->string('provider_id', 80)->index();
            $table->string('type', 24);
            $table->timestampTz('received_at')->useCurrent();
        });
        $db->statement('GRANT SELECT, INSERT ON biophlo.mail_outbox, biophlo.delivery_events TO biophlo_runtime');
        $db->statement('GRANT UPDATE (encrypted_content, provider_id, state, attempts, run_after) ON biophlo.mail_outbox TO biophlo_runtime');
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('biophlo.delivery_events');
        Schema::connection($this->connection)->dropIfExists('biophlo.mail_outbox');
    }
};
