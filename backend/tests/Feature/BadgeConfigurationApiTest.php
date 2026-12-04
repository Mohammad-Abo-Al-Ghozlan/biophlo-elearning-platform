<?php

namespace Tests\Feature;

use App\Contracts\BadgeArtworkResolver;
use App\Http\Controllers\BadgeRewardRuleController;
use App\Http\Middleware\RequireAchievementPermission;
use App\Http\Middleware\RequireCourseManager;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class BadgeConfigurationApiTest extends PostgresTestCase
{
    private const BADGES = '/api/v1/admin/achievements';

    private const REWARDS = '/api/v1/admin/badge-rewards';

    private ?string $prefix = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix = 'a01-'.bin2hex(random_bytes(5)).'-';
        $this->actingAs(new GenericUser(['id' => 'achievement-manager']));
        foreach ([RequireAchievementPermission::MANAGE_BADGES, RequireAchievementPermission::MANAGE_REWARDS, RequireCourseManager::ABILITY] as $ability) {
            Gate::define($ability, fn (GenericUser $actor): bool => $actor->id === 'achievement-manager');
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->prefix !== null) {
                $db = DB::connection('pgsql_migrations');
                $db->table('biophlo.badge_definitions')->where('name', 'like', $this->prefix.'%')->delete();
                $db->table('biophlo.reward_rules')->where('name', 'like', $this->prefix.'%')->delete();
                $db->table('biophlo.courses')->where('slug', 'like', $this->prefix.'%')->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_badges_can_be_configured_listed_and_retired_without_breaking_course_references(): void
    {
        $course = $this->course();
        $image = (string) Str::uuid7();
        $this->mockArtwork([$image => ['mime_type' => 'image/webp', 'size_bytes' => 15000, 'ready' => true]]);
        $fields = $this->badgeFields($course, $image);
        $id = $this->postJson(self::BADGES, $fields)
            ->assertCreated()->assertJsonPath('data.active', false)
            ->assertJsonPath('data.criteria.min_final_score_percent', 80)
            ->assertJsonPath('data.image_media_id', $image)->json('data.id');
        $alias = '/api/v1/admin/badges';
        $item = $alias.'/'.$id;
        $this->getJson($alias.'?per_page=1')->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('meta', ['page' => 1, 'per_page' => 1, 'total' => 1]);
        $this->patchJson($item, ['active' => true, 'criteria' => ['type' => 'manual']])->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.criteria.min_completion_percent', null)
            ->assertJsonPath('data.criteria.min_final_score_percent', null);

        $this->deleteJson('/api/v1/admin/courses/'.$course)->assertConflict();
        $this->deleteJson($item)->assertNoContent();
        $first = $this->getJson($item)->assertOk()->assertJsonPath('data.active', false)->json('data.retired_at');
        $this->assertIsString($first);
        $this->deleteJson($item)->assertNoContent();
        $this->getJson($item)->assertOk()->assertJsonPath('data.retired_at', $first);
        $this->patchJson($item, ['active' => true])->assertConflict();
    }

    public function test_invalid_criteria_courses_and_artwork_are_rejected(): void
    {
        $course = $this->course();
        $image = (string) Str::uuid7();
        $fields = $this->badgeFields($course, $image);
        $this->postJson(self::BADGES, $fields)->assertUnprocessable()->assertJsonValidationErrors('image_media_id');
        $this->postJson(self::BADGES, array_replace($fields, ['course_id' => (string) Str::uuid7()]))
            ->assertUnprocessable()->assertJsonValidationErrors('course_id');
        $this->postJson(self::BADGES, array_replace($fields, ['criteria' => ['type' => 'course_completion']]))
            ->assertUnprocessable()->assertJsonValidationErrors('criteria.min_completion_percent');
        $this->postJson(self::BADGES, array_replace($fields, ['criteria' => ['type' => 'manual', 'min_final_score_percent' => 80]]))
            ->assertUnprocessable()->assertJsonValidationErrors('criteria.min_final_score_percent');
        $this->postJson(self::BADGES, array_replace($fields, ['criteria' => [
            'type' => 'course_completion', 'min_completion_percent' => 101, 'min_final_score_percent' => -1,
        ]]))->assertUnprocessable()->assertJsonValidationErrors(['criteria.min_completion_percent', 'criteria.min_final_score_percent']);

        $quarantined = (string) Str::uuid7();
        $tooLarge = (string) Str::uuid7();
        $this->mockArtwork([
            $image => ['mime_type' => 'image/svg+xml', 'size_bytes' => 400, 'ready' => true],
            $quarantined => ['mime_type' => 'image/png', 'size_bytes' => 20000, 'ready' => false],
            $tooLarge => ['mime_type' => 'image/jpeg', 'size_bytes' => 2 * 1024 * 1024 + 1, 'ready' => true],
        ]);
        foreach ([$image, $quarantined, $tooLarge, (string) Str::uuid7(), 'https://example.test/badge.png'] as $invalidImage) {
            $this->postJson(self::BADGES, array_replace($fields, ['image_media_id' => $invalidImage]))
                ->assertUnprocessable()->assertJsonValidationErrors('image_media_id');
        }
        $this->getJson(self::BADGES)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_only_authorized_bonus_resources_are_accepted_as_rewards(): void
    {
        $target = (string) Str::uuid7();
        $fields = [
            'name' => $this->prefix.'Reward',
            'required_badges' => 5,
            'reward_kind' => 'bonus_resource',
            'target_id' => $target,
        ];
        foreach (['discount', 'free_course', 'custom_reward'] as $unsupported) {
            $this->postJson(self::REWARDS, array_replace($fields, ['reward_kind' => $unsupported]))
                ->assertUnprocessable()->assertJsonValidationErrors('reward_kind');
        }
        $this->postJson(self::REWARDS, array_replace($fields, ['required_badges' => 0]))
            ->assertUnprocessable()->assertJsonValidationErrors('required_badges');
        $this->postJson(self::REWARDS, $fields)->assertUnprocessable()->assertJsonValidationErrors('target_id');

        Gate::define(BadgeRewardRuleController::ASSIGN_RESOURCE, fn (GenericUser $actor, string $id): bool => $id === $target);
        $id = $this->postJson(self::REWARDS, $fields)->assertCreated()
            ->assertJsonPath('data.active', false)->assertJsonPath('data.repeatable', false)
            ->assertJsonPath('data.reward_kind', 'bonus_resource')->json('data.id');
        $item = '/api/v1/admin/reward-rules/'.$id;
        $this->patchJson($item, ['active' => true, 'repeatable' => true])->assertOk()
            ->assertJsonPath('data.active', true)->assertJsonPath('data.repeatable', true);
        $this->patchJson($item, ['target_id' => (string) Str::uuid7()])->assertUnprocessable()->assertJsonValidationErrors('target_id');
        $this->getJson($item)->assertOk()->assertJsonPath('data.target_id', $target);
        $this->deleteJson($item)->assertNoContent();
        $this->getJson($item)->assertOk()->assertJsonPath('data.active', false);
        $this->patchJson($item, ['active' => true])->assertConflict();
    }

    private function course(): string
    {
        $id = (string) Str::uuid7();
        DB::table('biophlo.courses')->insert([
            'id' => $id, 'slug' => $this->prefix.'course', 'title' => 'Badge course', 'locale' => 'en',
        ]);

        return $id;
    }

    /** @return array<string, mixed> */
    private function badgeFields(string $course, string $image): array
    {
        return [
            'name' => $this->prefix.'Badge',
            'course_id' => $course,
            'image_media_id' => $image,
            'criteria' => ['type' => 'course_completion', 'min_completion_percent' => 100, 'min_final_score_percent' => 80],
        ];
    }

    /** @param array<string, array{mime_type: string, size_bytes: int, ready: bool}> $images */
    private function mockArtwork(array $images): void
    {
        $this->mock(BadgeArtworkResolver::class)->shouldReceive('lookup')->andReturnUsing(
            fn (GenericUser $actor, string $id): ?array => $actor->id === 'achievement-manager' ? ($images[$id] ?? null) : null,
        );
    }
}
