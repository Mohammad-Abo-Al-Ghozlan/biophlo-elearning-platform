<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

final class ApiBaselineTest extends TestCase
{
    public function test_correlation_ids_are_server_generated_and_present_on_errors(): void
    {
        $healthy = $this->get('/up', ['X-Request-ID' => 'caller-provided'])->assertOk();
        $invalid = $this->get('/api/v1/taxonomies?type=unknown')
            ->assertUnprocessable()
            ->assertJsonStructure(['message', 'errors' => ['type']]);

        $id = $this->assertApiRequestId($healthy);
        $errorId = $this->assertApiRequestId($invalid);
        $this->assertNotSame($id, $errorId);
    }

    public function test_private_identity_responses_are_json_and_not_cacheable(): void
    {
        $this->get('/api/v1/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_debug_mode_still_redacts_api_failures_and_keeps_protocol_headers(): void
    {
        Config::set('app.debug', true);
        Route::get('/api/v1/admin/test-failure', static fn () => throw new RuntimeException('Internal diagnostic text.'));

        $this->assertApiError($this->get('/api/v1/admin/test-failure'), 500)
            ->assertExactJson(['message' => 'Server Error'])
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertApiError($this->post('/api/v1/taxonomies'), 405)->assertHeader('Allow', 'GET, HEAD')
            ->assertJsonMissingPath('trace')->assertJsonMissingPath('exception')->assertJsonMissingPath('file');
        $this->assertApiError($this->get('/api/v1/taxonomies?page=0'), 422)->assertJsonValidationErrors('page');
    }
}
