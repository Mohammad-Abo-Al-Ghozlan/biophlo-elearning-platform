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
        Schema::connection('pgsql_migrations')->create('biophlo.foundation_markers', function (Blueprint $table): void {
            $table->string('name', 64)->primary();
            $table->timestampTz('installed_at')->useCurrent();
        });

        $db = DB::connection('pgsql_migrations');
        $db->table('biophlo.foundation_markers')->insert(['name' => 'api-foundation-v1']);
        $db->statement('GRANT SELECT ON TABLE biophlo.foundation_markers TO biophlo_runtime');
    }

    public function down(): void
    {
        Schema::connection('pgsql_migrations')->dropIfExists('biophlo.foundation_markers');
    }
};
