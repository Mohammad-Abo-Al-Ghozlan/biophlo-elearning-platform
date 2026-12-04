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
        $schema->create('biophlo.cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });
        $schema->create('biophlo.cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });

        DB::connection('pgsql_migrations')
            ->statement('GRANT SELECT, INSERT, UPDATE, DELETE ON biophlo.cache, biophlo.cache_locks TO biophlo_runtime');
    }

    public function down(): void
    {
        $schema = Schema::connection('pgsql_migrations');
        $schema->dropIfExists('biophlo.cache_locks');
        $schema->dropIfExists('biophlo.cache');
    }
};
