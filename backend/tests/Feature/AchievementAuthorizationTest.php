<?php

namespace Tests\Feature;

use App\Contracts\ManualBadgeAwarder;
use App\Http\Middleware\RequireAchievementPermission;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AchievementAuthorizationTest extends TestCase
{
    #[DataProvider('routes')]
    public function test_achievement_endpoints_require_server_side_authorization(string $method, string $path): void
    {
        $this->call($method, $path)->assertUnauthorized();

        $this->actingAs(new GenericUser(['id' => 'unassigned']));
        $this->json($method, $path, ['role' => 'admin'], ['X-Role' => 'admin'])->assertForbidden();
    }

    public function test_manual_award_requires_its_own_permission_and_calls_the_award_service(): void
    {
        $path = '/api/v1/admin/badge-awards';
        $payload = [
            'badge_id' => strtoupper((string) Str::uuid7()),
            'learner_id' => (string) Str::uuid7(),
            'reason' => 'Verified learner achievement',
            'client_request_id' => (string) Str::uuid7(),
        ];
        $actor = new GenericUser(['id' => 'reviewer']);
        $this->actingAs($actor);
        Gate::define(RequireAchievementPermission::MANAGE_BADGES, fn (): bool => true);
        $this->postJson($path, $payload)->assertForbidden();

        Gate::define(RequireAchievementPermission::AWARD_BADGES, fn (): bool => true);
        $this->postJson($path, array_diff_key($payload, ['reason' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($path, $payload)->assertServiceUnavailable();

        $id = (string) Str::uuid7();
        $this->mock(ManualBadgeAwarder::class)->shouldReceive('award')
            ->twice()->with($actor, strtolower($payload['badge_id']), $payload['learner_id'], $payload['reason'], $payload['client_request_id'])
            ->andReturn($id);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson($path, $payload)->assertOk()->assertJsonPath('data.id', $id);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function routes(): array
    {
        $routes = ['manual award' => ['POST', '/api/v1/admin/badge-awards']];
        foreach (['achievements', 'badges', 'badge-rewards', 'reward-rules'] as $type) {
            $list = '/api/v1/admin/'.$type;
            $item = $list.'/a1d739d8-ce37-47d3-81fe-292d64bea720';
            $routes[$type.' list'] = ['GET', $list];
            $routes[$type.' create'] = ['POST', $list];
            $routes[$type.' read'] = ['GET', $item];
            $routes[$type.' edit'] = ['PATCH', $item];
            $routes[$type.' retire'] = ['DELETE', $item];
        }

        return $routes;
    }
}
