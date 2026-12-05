<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class AnnouncementApiTest extends PostgresTestCase
{
    private const ADMIN = '/api/v1/admin/announcements';

    private const FEED = '/api/v1/me/announcements';

    /** @var list<string> */
    private array $announcements = [];

    /** @var list<string> */
    private array $cohorts = [];

    /** @var list<string> */
    private array $courses = [];

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement("SET TIME ZONE 'Asia/Beirut'");
    }

    protected function tearDown(): void
    {
        try {
            $db = DB::connection('pgsql_migrations');
            $db->table('biophlo.announcements')->whereIn('id', $this->announcements)->delete();
            $db->table('biophlo.courses')->whereIn('id', $this->courses)->delete();
            $db->table('biophlo.cohorts')->whereIn('id', $this->cohorts)->delete();
        } finally {
            parent::tearDown();
        }
    }

    public function test_feed_and_read_receipts_are_limited_to_the_current_audience(): void
    {
        $this->getJson(self::FEED)->assertUnauthorized();
        $learner = $this->fixtureUser();
        $peer = $this->fixtureUser();
        $outsider = $this->fixtureUser();
        $this->actingAs($this->fixtureUser('admin'));
        $cohort = $this->cohort($learner, $peer);
        $other = $this->cohort($outsider);
        $visible = $this->draft(['audience_type' => 'cohort', 'cohort_ids' => [$cohort]]);
        $second = $this->draft(['audience_type' => 'cohort', 'cohort_ids' => [$cohort], 'category' => 'community']);
        $hidden = $this->draft(['audience_type' => 'cohort', 'cohort_ids' => [$other]]);
        $draft = $this->draft(['audience_type' => 'cohort', 'cohort_ids' => [$cohort]]);
        foreach ([$visible, $second, $hidden] as $id) {
            $this->postJson(self::ADMIN.'/'.$id.'/publish')->assertOk();
        }

        $this->actingAs($learner);
        $this->getJson(self::FEED.'?category=course_update')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $visible)
            ->assertJsonPath('data.0.read_at', null)->assertJsonPath('data.0.author', 'Synthetic fixture')
            ->assertJsonMissingPath('data.0.cohort_ids');
        $this->patchJson(self::FEED.'/'.$hidden, ['read' => true])->assertNotFound();
        $this->patchJson(self::FEED.'/'.$draft, ['read' => true])->assertNotFound();
        $receipt = $this->patchJson(self::FEED.'/'.$visible, ['read' => true])->assertOk()->json('data.read_at');
        $this->assertIsString($receipt);
        $this->postJson(self::FEED.'/read-all')->assertNoContent();
        $this->postJson(self::FEED.'/read-all')->assertNoContent();
        $this->assertDatabaseHas('biophlo.announcement_reads', ['announcement_id' => $second, 'learner_id' => $learner->id]);
        $this->assertDatabaseMissing('biophlo.announcement_reads', ['announcement_id' => $hidden, 'learner_id' => $learner->id]);
        $this->patchJson(self::FEED.'/'.$visible, ['read' => true])->assertOk()->assertJsonPath('data.read_at', $receipt);
        $this->patchJson(self::FEED.'/'.$visible, ['read' => false])->assertOk()->assertJsonPath('data.read_at', null);
        $this->getJson(self::ADMIN)->assertForbidden();

        $this->actingAs($peer);
        $this->getJson(self::FEED.'?category=community')->assertOk()->assertJsonPath('data.0.read_at', null);
        $this->actingAs($outsider);
        $this->patchJson(self::FEED.'/'.$second, ['read' => true])->assertNotFound();
        $this->getJson(self::FEED)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $hidden);
    }

    public function test_course_scope_and_links_restrict_instructors_and_learners(): void
    {
        $admin = $this->fixtureUser('admin');
        $instructor = $this->fixtureUser('instructor');
        $learner = $this->fixtureUser();
        $outsider = $this->fixtureUser();
        $this->actingAs($admin);
        $course = $this->course($instructor);
        $otherCourse = $this->course();
        $cohort = $this->cohort($learner);
        $this->cohort($outsider);
        $links = '/api/v1/admin/courses/'.$course.'/announcement-cohorts';
        $this->putJson($links, ['cohort_ids' => [$cohort]])->assertOk()->assertJsonPath('data.cohort_ids.0', $cohort);
        $other = $this->draft(['audience_type' => 'course', 'course_id' => $otherCourse]);

        $this->actingAs($instructor);
        $this->putJson($links, ['cohort_ids' => []])->assertForbidden();
        $this->postJson(self::ADMIN, $this->content() + ['audience_type' => 'cohort', 'cohort_ids' => [$cohort]])->assertForbidden();
        $this->postJson(self::ADMIN, $this->content() + ['audience_type' => 'course', 'course_id' => $otherCourse])->assertForbidden();
        $this->getJson(self::ADMIN.'/'.$other)->assertNotFound();
        $own = $this->draft(['audience_type' => 'course', 'course_id' => $course]);
        $this->getJson(self::ADMIN)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $own);
        $this->patchJson(self::ADMIN.'/'.$own, ['version' => 1, 'title' => 'Course update'])->assertOk()->assertJsonPath('data.version', 2);
        $this->patchJson(self::ADMIN.'/'.$own, ['version' => 1, 'title' => 'Stale edit'])->assertConflict();
        $this->postJson(self::ADMIN.'/'.$own.'/publish', ['version' => 2])->assertOk()->assertJsonPath('data.status', 'published');
        $this->deleteJson(self::ADMIN.'/'.$own)->assertConflict();
        $this->getJson(self::FEED)->assertForbidden();

        $this->actingAs($learner);
        $this->getJson(self::FEED)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $own);
        $this->actingAs($outsider);
        $this->getJson(self::FEED)->assertOk()->assertJsonPath('meta.total', 0);

        $this->actingAs($admin);
        $this->putJson($links, ['cohort_ids' => []])->assertOk();
        $this->actingAs($learner);
        $this->getJson(self::FEED)->assertOk()->assertJsonPath('meta.total', 0);
        $this->patchJson(self::FEED.'/'.$own, ['read' => true])->assertNotFound();
    }

    public function test_schedule_is_idempotent_and_respects_expiry_and_current_staff_assignment(): void
    {
        $admin = $this->fixtureUser('admin');
        $instructor = $this->fixtureUser('instructor');
        $learner = $this->fixtureUser();
        $this->actingAs($admin);
        $cohort = $this->cohort($learner);
        $course = $this->course($instructor);
        $this->putJson('/api/v1/admin/courses/'.$course.'/announcement-cohorts', ['cohort_ids' => [$cohort]])->assertOk();
        $expiresAt = now()->addMinutes(5)->toIso8601String();
        $direct = $this->draft(['audience_type' => 'cohort', 'cohort_ids' => [$cohort], 'expires_at' => $expiresAt]);
        $schedule = ['action' => 'schedule', 'publish_at' => now()->addMinutes(2)->toIso8601String(), 'version' => 1];
        $this->postJson(self::ADMIN.'/'.$direct.'/publish', ['action' => 'schedule', 'publish_at' => $expiresAt])->assertUnprocessable();
        $this->postJson(self::ADMIN.'/'.$direct.'/publish', $schedule)->assertOk()->assertJsonPath('data.version', 2);
        $this->postJson(self::ADMIN.'/'.$direct.'/publish', $schedule)->assertOk()->assertJsonPath('data.version', 2);
        $this->artisan('announcements:publish-due')->expectsOutput('Published: 0; returned to draft: 0.')->assertSuccessful();

        $this->actingAs($instructor);
        $revoked = $this->draft(['audience_type' => 'course', 'course_id' => $course]);
        $this->postJson(self::ADMIN.'/'.$revoked.'/publish', $schedule)->assertOk();
        DB::connection('pgsql_migrations')->table('biophlo.course_instructors')->where('course_id', $course)->delete();
        $this->actingAs($learner);
        $this->getJson(self::FEED)->assertOk()->assertJsonPath('meta.total', 0);
        $this->travel(3)->minutes();
        $this->artisan('announcements:publish-due')->expectsOutput('Published: 1; returned to draft: 1.')->assertSuccessful();
        $this->artisan('announcements:publish-due')->expectsOutput('Published: 0; returned to draft: 0.')->assertSuccessful();
        $this->assertDatabaseHas('biophlo.announcements', ['id' => $direct, 'status' => 'published', 'version' => 3]);
        $this->assertDatabaseHas('biophlo.announcements', ['id' => $revoked, 'status' => 'draft', 'published_at' => null]);
        $this->getJson(self::FEED)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $direct);
        $this->travel(3)->minutes();
        $this->getJson(self::FEED)->assertOk()->assertJsonPath('meta.total', 0);
        $this->patchJson(self::FEED.'/'.$direct, ['read' => true])->assertNotFound();
        $this->travelBack();
    }

    /** @return array<string, string> */
    private function content(): array
    {
        return ['title' => 'Announcement fixture', 'body' => 'The fixture contains plain text.', 'category' => 'course_update'];
    }

    /** @param array<string, mixed> $target */
    private function draft(array $target): string
    {
        $id = $this->postJson(self::ADMIN, $target + $this->content())
            ->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->announcements[] = $id;

        return $id;
    }

    private function cohort(User ...$learners): string
    {
        $route = '/api/v1/admin/cohorts';
        $id = $this->postJson($route, ['name' => 'Announcement roster', 'status' => 'active'])->assertCreated()->json('data.id');
        $this->cohorts[] = $id;
        $this->postJson($route.'/'.$id.'/members', ['learner_ids' => array_map(fn (User $user): string => $user->id, $learners)])->assertOk();

        return $id;
    }

    private function course(?User $instructor = null): string
    {
        $id = $this->postJson('/api/v1/admin/courses', [
            'slug' => 'announcement-'.Str::lower((string) Str::ulid()), 'title' => 'Announcement course',
            'locale' => 'en', 'instructor_id' => $instructor?->id,
        ])->assertCreated()->json('data.id');
        $this->courses[] = $id;

        return $id;
    }
}
