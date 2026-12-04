<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireTaxonomyManager;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TaxonomyAuthorizationTest extends TestCase
{
    #[DataProvider('protectedRoutes')]
    public function test_every_admin_operation_requires_an_identity_and_permission(string $method, string $path): void
    {
        // The non-JSON request exercises the same denial without relying on a login redirect.
        $this->call($method, $path)->assertUnauthorized();
        $this->actingAs(new GenericUser(['id' => 'learner']));
        Gate::define(RequireTaxonomyManager::ABILITY, fn (GenericUser $user): bool => $user->id === 'manager');
        $this->json($method, $path, ['role' => 'admin'], ['X-Role' => 'admin'])->assertForbidden();
    }

    public function test_no_provisioned_gate_means_no_access(): void
    {
        $this->actingAs(new GenericUser(['id' => 'manager']));

        $this->getJson('/api/v1/admin/taxonomies/subjects')->assertForbidden();
    }

    /** @return array<string, array{string, string}> */
    public static function protectedRoutes(): array
    {
        $list = '/api/v1/admin/taxonomies/subjects';
        $item = $list.'/a1d739d8-ce37-47d3-81fe-292d64bea720';

        return [
            'list' => ['GET', $list],
            'create' => ['POST', $list],
            'read' => ['GET', $item],
            'edit and archive' => ['PATCH', $item],
            'delete' => ['DELETE', $item],
        ];
    }
}
