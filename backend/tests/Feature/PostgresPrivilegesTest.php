<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class PostgresPrivilegesTest extends PostgresTestCase
{
    public function test_fresh_migration_writes_the_health_marker_under_the_migrator(): void
    {
        $this->getJson('/api/v1/health/ready')->assertOk()->assertExactJson(['status' => 'ok']);

        $migrationDb = DB::connection('pgsql_migrations');
        $this->assertSame('biophlo_migrator', $migrationDb->scalar('SELECT current_user'));
        $this->assertSame(1, $migrationDb->table('biophlo.migrations')
            ->where('migration', '2026_12_03_000000_create_foundation_markers')->count());
        $this->assertSame(1, $migrationDb->table('biophlo.migrations')
            ->where('migration', '2026_12_04_000000_create_taxonomies')->count());
        $this->assertSame('biophlo_runtime', DB::connection()->scalar('SELECT current_user'));

        if (Config::string('database.connections.pgsql.sslmode') === 'verify-full') {
            $this->assertTrue(DB::connection()->scalar('SELECT ssl FROM pg_stat_ssl WHERE pid = pg_backend_pid()'));
        }
    }

    #[DataProvider('forbiddenStatements')]
    public function test_runtime_privileges_are_denied_by_postgresql(string $statement): void
    {
        // A disposable loopback DB only; roll back even if a bad grant lets the statement run.
        $pdo = DB::connection('pgsql')->getPdo();
        $pdo->beginTransaction();
        try {
            $pdo->exec($statement);
            $this->fail('A forbidden statement succeeded for the runtime login.');
        } catch (PDOException $exception) {
            $this->assertSame('42501', $exception->getCode(), $exception->getMessage());
        } finally {
            $pdo->rollBack();
        }
    }

    /** @return array<string, array{string}> */
    public static function forbiddenStatements(): array
    {
        return [
            'create in application schema' => ['CREATE TABLE biophlo._permission_probe (id integer)'],
            'create in public schema' => ['CREATE TABLE public._permission_probe (id integer)'],
            'create new schema' => ['CREATE SCHEMA _permission_probe'],
            'drop application schema' => ['DROP SCHEMA biophlo CASCADE'],
            'read migration history' => ['SELECT * FROM biophlo.migrations'],
            'write health marker' => ["DELETE FROM biophlo.foundation_markers WHERE name = 'api-foundation-v1'"],
            'change taxonomy type' => ["UPDATE biophlo.taxonomies SET type = 'grades' WHERE false"],
            'truncate taxonomies' => ['TRUNCATE TABLE biophlo.taxonomies'],
            'change identity status' => ["UPDATE biophlo.users SET status = 'suspended' WHERE false"],
            'change role keys' => ["UPDATE biophlo.roles SET key = 'staff' WHERE false"],
            'drop role memberships' => ['DELETE FROM biophlo.user_roles WHERE false'],
            'edit prerequisite audit' => ["UPDATE biophlo.course_prerequisite_override_events SET reason = 'edited history' WHERE false"],
            'delete prerequisite audit' => ['DELETE FROM biophlo.course_prerequisite_override_events WHERE false'],
            'assume migrator role' => ['SET ROLE biophlo_migrator'],
        ];
    }
}
