<?php

namespace Tests;

use App\Http\Middleware\AssignRequestId;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Cookies and signed links need a real key; never use a deployed key for tests.
        Config::set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    protected function assertApiRequestId(TestResponse $response): string
    {
        $id = $response->headers->get(AssignRequestId::HEADER);
        $this->assertIsString($id);
        $this->assertTrue(Str::isUuid($id));

        return $id;
    }

    protected function assertApiError(TestResponse $response, int $status, ?string $code = null): TestResponse
    {
        $response->assertStatus($status)->assertHeader('Content-Type', 'application/json')->assertJsonStructure(['message']);
        $this->assertIsString($response->json('message'));
        $this->assertApiRequestId($response);
        if ($code !== null) {
            $response->assertJsonPath('code', $code);
        }

        return $response;
    }

    protected function assertApiPage(TestResponse $response, int $page, int $perPage, int $total, int $count): TestResponse
    {
        $response->assertOk()->assertHeader('Content-Type', 'application/json')->assertJsonCount($count, 'data')->assertJsonPath('meta.page', $page)
            ->assertJsonPath('meta.per_page', $perPage)->assertJsonPath('meta.total', $total);
        $this->assertApiRequestId($response);

        return $response;
    }
}
