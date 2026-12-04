<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\TestCase;

final class SecurityBoundaryTest extends TestCase
{
    public function test_origin_allowlist_and_headers_apply_to_successes_and_errors(): void
    {
        Config::set('cors.allowed_origins', ['https://biophlo.example.test']);
        $this->getJson('/api/v1/me', ['Origin' => 'https://different.example.test'])
            ->assertForbidden()->assertJsonPath('message', 'Origin not allowed.')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Request-ID');

        $this->call('OPTIONS', '/login', server: [
            'HTTP_ORIGIN' => 'https://biophlo.example.test',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', 'https://biophlo.example.test')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
        $this->get('/up')->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy');
    }

    public function test_production_ignores_forwarded_tls_from_untrusted_peers(): void
    {
        Config::set('app.url', 'https://biophlo.example.test');
        $this->app->instance('env', 'production');
        try {
            $this->getJson('http://biophlo.example.test/api/v1/me', ['X-Forwarded-Proto' => 'https'])
                ->assertForbidden()->assertJsonPath('message', 'HTTPS is required.');
            $this->getJson('https://biophlo.example.test/api/v1/me')
                ->assertUnauthorized()->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        } finally {
            SymfonyRequest::setTrustedHosts([]);
        }
    }

    public function test_server_errors_do_not_expose_sensitive_exception_messages(): void
    {
        Log::spy();
        Route::get('/api/v1/_security-fixture', fn () => throw new RuntimeException('redaction-sentinel'));
        $this->getJson('/api/v1/_security-fixture')->assertInternalServerError()
            ->assertHeader('X-Request-ID')->assertDontSee('redaction-sentinel');
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'BIOPHLO internal failure.' && array_keys($context) === ['request_id', 'exception_type']);
    }
}
