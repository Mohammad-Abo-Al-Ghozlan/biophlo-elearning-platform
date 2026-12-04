<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

final class HealthTest extends TestCase
{
    public function test_liveness_does_not_depend_on_the_database(): void
    {
        DB::shouldReceive('connection')->never();
        $this->get('/up')->assertOk();
    }

    public function test_ready_returns_no_details_beyond_status(): void
    {
        DB::shouldReceive('connection->selectOne')->once()->andReturn((object) ['db_role' => 'biophlo_runtime']);

        $this->getJson('/api/v1/health/ready')->assertOk()->assertExactJson(['status' => 'ok']);
    }

    public function test_missing_marker_or_incorrect_role_fails_readiness(): void
    {
        DB::shouldReceive('connection->selectOne')->twice()->andReturn(null, (object) ['db_role' => 'biophlo_migrator']);

        $this->getJson('/api/v1/health/ready')->assertServiceUnavailable()->assertExactJson(['status' => 'unavailable']);
        $this->getJson('/api/v1/health/ready')->assertServiceUnavailable()->assertExactJson(['status' => 'unavailable']);
    }

    public function test_database_errors_do_not_leak_connection_details(): void
    {
        DB::shouldReceive('connection->selectOne')->once()->andThrow(new PDOException('internal connection details'));

        $this->getJson('/api/v1/health/ready')->assertServiceUnavailable()->assertExactJson(['status' => 'unavailable']);
    }
}
