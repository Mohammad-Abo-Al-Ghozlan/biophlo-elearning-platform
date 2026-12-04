<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireCohortAccess;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CohortAuthorizationTest extends TestCase
{
    #[DataProvider('routes')]
    public function test_cohort_endpoints_require_server_side_authorization(string $method, string $path): void
    {
        $this->call($method, $path)->assertUnauthorized();

        $this->actingAs(new GenericUser(['id' => 'unassigned']));
        $this->json($method, $path)->assertForbidden();

        Gate::define(RequireCohortAccess::MANAGE, fn (GenericUser $user): bool => $user->id === 'manager');
        $this->json($method, $path, ['role' => 'admin'], ['X-Role' => 'admin'])->assertForbidden();
    }

    /** @return array<string, array{string, string}> */
    public static function routes(): array
    {
        $list = '/api/v1/admin/cohorts';
        $item = $list.'/a1d739d8-ce37-47d3-81fe-292d64bea720';
        $members = $item.'/members';

        return [
            'list cohorts' => ['GET', $list],
            'create cohort' => ['POST', $list],
            'read cohort' => ['GET', $item],
            'update cohort' => ['PATCH', $item],
            'delete cohort' => ['DELETE', $item],
            'list members' => ['GET', $members],
            'add members' => ['POST', $members],
            'remove member' => ['DELETE', $members.'/a1d739d8-ce37-47d3-81fe-292d64bea721'],
        ];
    }
}
