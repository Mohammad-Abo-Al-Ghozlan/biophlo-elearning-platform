<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

final class DeploymentChecks
{
    public const HEARTBEAT = 'biophlo:ops:scheduler-heartbeat';

    public function beat(): void
    {
        if (! Cache::put(self::HEARTBEAT, now()->timestamp, now()->addMinutes(4))) {
            throw new LogicException('Could not write scheduler heartbeat.');
        }
    }

    public function schedulerReady(): bool
    {
        try {
            $heartbeat = Cache::get(self::HEARTBEAT);

            return is_int($heartbeat) && $heartbeat <= now()->timestamp && $heartbeat >= now()->subMinutes(3)->timestamp;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, bool> */
    public function preflight(bool $migration): array
    {
        $connection = DB::connection($migration ? 'pgsql_migrations' : 'pgsql');
        $status = $connection->selectOne(<<<'SQL'
            SELECT current_user AS role_name,
                has_schema_privilege(current_user, 'biophlo', 'USAGE') AS schema_usage,
                has_schema_privilege(current_user, 'biophlo', 'CREATE') AS schema_create,
                current_setting('TimeZone') AS timezone,
                COALESCE((SELECT ssl FROM pg_stat_ssl WHERE pid = pg_backend_pid()), false) AS encrypted
            SQL);
        $role = $migration ? 'biophlo_migrator' : 'biophlo_runtime';
        $checks = [
            'database_role' => ($status->role_name ?? null) === $role,
            'schema_usage' => ($status->schema_usage ?? null) === true,
            'schema_ddl_boundary' => ($status->schema_create ?? null) === $migration,
            'database_timezone_utc' => ($status->timezone ?? null) === 'UTC',
            'connection_policy' => app()->environment(['local', 'testing']) || ($status->encrypted ?? null) === true,
        ];
        if (! $migration) {
            $checks['foundation_ready'] = $connection->table('biophlo.foundation_markers')->where('name', 'api-foundation-v1')->exists();
            $checks['runtime_has_no_migration_secret'] = app()->environment(['local', 'testing']) || (string) config('database.connections.pgsql_migrations.password') === '';
        }

        return $checks;
    }
}
