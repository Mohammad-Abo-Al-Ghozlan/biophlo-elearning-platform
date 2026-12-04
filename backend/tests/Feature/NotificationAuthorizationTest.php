<?php

namespace Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Str;
use Tests\TestCase;

final class NotificationAuthorizationTest extends TestCase
{
    public function test_inbox_and_preference_routes_require_an_authenticated_identity(): void
    {
        $inbox = '/api/v1/me/notifications';
        $item = $inbox.'/'.Str::uuid7();
        $preferences = '/api/v1/me/notification-preferences';

        foreach ([
            ['GET', $inbox], ['PATCH', $item], ['DELETE', $item], ['POST', $inbox.'/read-all'],
            ['GET', $preferences], ['PATCH', $preferences],
        ] as [$method, $path]) {
            $this->call($method, $path)->assertUnauthorized();
        }
    }

    public function test_template_routes_require_the_template_permission(): void
    {
        $templates = '/api/v1/admin/notification-templates';
        $item = $templates.'/'.Str::uuid7();
        $this->call('GET', $templates)->assertUnauthorized();

        $this->actingAs(new GenericUser(['id' => (string) Str::uuid7()]));
        foreach ([['GET', $templates], ['POST', $templates], ['GET', $item], ['PATCH', $item]] as [$method, $path]) {
            $this->json($method, $path, ['role' => 'admin'], ['X-Role' => 'admin'])->assertForbidden();
        }
    }
}
