<?php

namespace Tests\Feature;

use Tests\TestCase;

final class ApiBaselineTest extends TestCase
{
    public function test_correlation_ids_are_server_generated_and_present_on_errors(): void
    {
        $healthy = $this->get('/up', ['X-Request-ID' => 'caller-provided'])->assertOk();
        $invalid = $this->get('/api/v1/taxonomies?type=unknown')
            ->assertUnprocessable()
            ->assertJsonStructure(['message', 'errors' => ['type']]);

        $id = $healthy->headers->get('X-Request-ID');
        $errorId = $invalid->headers->get('X-Request-ID');
        $uuid = '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';
        $this->assertIsString($id);
        $this->assertIsString($errorId);
        $this->assertMatchesRegularExpression($uuid, $id);
        $this->assertMatchesRegularExpression($uuid, $errorId);
        $this->assertNotSame($id, $errorId);
    }

    public function test_private_identity_responses_are_json_and_not_cacheable(): void
    {
        $this->get('/api/v1/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }
}
