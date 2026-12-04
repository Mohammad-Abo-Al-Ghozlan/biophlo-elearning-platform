<?php

namespace Tests\Feature;

use App\Http\Controllers\CoursePrerequisiteController;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CoursePrerequisiteAuthorizationTest extends TestCase
{
    public function test_prerequisite_and_audit_routes_fail_closed_without_scoped_grants(): void
    {
        $path = '/api/v1/admin/courses/'.Str::uuid7();
        $graph = $path.'/prerequisites';
        $overrides = $path.'/prerequisite-overrides/'.Str::uuid7();
        $routes = [['GET', $graph], ['PUT', $graph], ['GET', $overrides], ['POST', $overrides]];

        foreach ($routes as [$method, $url]) {
            $this->json($method, $url)->assertUnauthorized();
        }
        $actor = (new User)->forceFill(['id' => (string) Str::uuid7(), 'status' => 'active', 'email_verified_at' => now()]);
        $this->actingAs($actor);
        foreach ($routes as [$method, $url]) {
            $this->json($method, $url, ['role' => 'owner'], ['X-Role' => 'owner'])->assertForbidden();
        }

        Gate::define(CoursePrerequisiteController::MANAGE, static fn (User $user): bool => true);
        $actor->email_verified_at = null;
        $this->getJson($graph)->assertForbidden()->assertJsonPath('message', 'Email verification required.');
    }
}
