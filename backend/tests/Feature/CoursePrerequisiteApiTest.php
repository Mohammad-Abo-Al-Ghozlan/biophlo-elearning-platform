<?php

namespace Tests\Feature;

use App\Contracts\TrustedCourseCompletions;
use App\Http\Controllers\CoursePrerequisiteController;
use App\Http\Middleware\RequireCourseManager;
use App\Models\User;
use App\Services\CoursePrerequisiteAccess;
use App\Services\CoursePrerequisiteGraph;
use App\Services\CoursePrerequisiteSet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class CoursePrerequisiteApiTest extends PostgresTestCase
{
    private const LIST = '/api/v1/admin/courses/';

    /** @var list<string> */
    private array $courses = [];

    /** @var list<string> */
    private array $users = [];

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actor = $this->identity();
        $this->actingAs($this->actor);
        Gate::define(CoursePrerequisiteController::MANAGE, fn (User $actor, string $courseId): bool => $actor->id === $this->actor->id
            && in_array($courseId, $this->courses, true));
    }

    protected function tearDown(): void
    {
        try {
            if ($this->courses !== [] || $this->users !== []) {
                $db = DB::connection('pgsql_migrations');
                $db->table('biophlo.course_prerequisite_override_events')->whereIn('course_id', $this->courses)->delete();
                $db->table('biophlo.course_prerequisites')->whereIn('course_id', $this->courses)->delete();
                $db->table('biophlo.courses')->whereIn('id', $this->courses)->delete();
                $db->table('biophlo.users')->whereIn('id', $this->users)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_edges_are_versioned_and_invalid_graph_mutations_leave_the_draft_unchanged(): void
    {
        [$a, $b, $c] = [$this->course(), $this->course(), $this->course()];
        $this->getJson(self::LIST.$a.'/prerequisites')->assertExactJson([
            'data' => ['course_id' => $a, 'version' => 0, 'prerequisite_course_ids' => []],
        ]);
        $this->replace($a, 0, [$b])->assertOk()->assertJsonPath('data.version', 1);
        $this->replace($b, 0, [$c])->assertOk();
        $this->replace($c, 0, [$a])->assertUnprocessable()->assertJsonValidationErrors('prerequisite_course_ids');
        $this->replace($c, 0, [$c])->assertUnprocessable()->assertJsonValidationErrors('prerequisite_course_ids');
        $this->replace($c, 0, [(string) Str::uuid7()])->assertUnprocessable()->assertJsonValidationErrors('prerequisite_course_ids');
        $this->replace($c, 0, [$this->course('archived')])->assertUnprocessable()->assertJsonValidationErrors('prerequisite_course_ids');
        $this->replace($c, 0, [$a, strtoupper($a)])->assertUnprocessable()->assertJsonValidationErrors('prerequisite_course_ids.0');
        $this->replace($this->course('published'), 0, [$c])->assertConflict();
        $this->getJson(self::LIST.$c.'/prerequisites')->assertOk()->assertJsonPath('data.version', 0);
        $this->replace($a, 0, [])->assertConflict();
        $this->replace($a, 1, [$b])->assertOk()->assertJsonPath('data.version', 1);
        $this->replace($a, 1, [])->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.prerequisite_course_ids', []);

        Gate::define(RequireCourseManager::ABILITY, fn (User $user): bool => $user->id === $this->actor->id);
        $this->deleteJson(self::LIST.$c)->assertConflict();
        $this->replace($b, 1, [])->assertOk();
        $this->deleteJson(self::LIST.$c)->assertNoContent();
    }

    public function test_writers_keep_the_graph_locked_until_the_transaction_finishes(): void
    {
        $graph = app(CoursePrerequisiteGraph::class);
        $a = $this->course();
        $b = $this->course();
        $otherConnection = DB::connection('pgsql_migrations');
        $tryLock = fn (): mixed => $otherConnection->transaction(fn (): mixed => $otherConnection->scalar(
            'SELECT pg_try_advisory_xact_lock(?, ?)',
            [CoursePrerequisiteGraph::LOCK_NAMESPACE, CoursePrerequisiteGraph::LOCK_KEY],
        ));

        DB::transaction(function () use ($graph, $a, $b, $tryLock): void {
            $graph->replace($a, 0, [$b]);
            $this->assertFalse($tryLock());
        });
        $this->assertTrue($tryLock());
        $this->replace($b, 0, [$a])->assertUnprocessable();
    }

    public function test_audited_exception_is_scoped_to_learner_course_and_version(): void
    {
        [$a, $b, $c, $unrelated] = [$this->course(), $this->course(), $this->course(), $this->course()];
        $learner = $this->identity(learner: true);
        $other = $this->identity(learner: true);
        $this->replace($a, 0, [$b])->assertOk();
        $this->replace($unrelated, 0, [$b])->assertOk();
        $graph = app(CoursePrerequisiteGraph::class);
        $guard = app(CoursePrerequisiteAccess::class);
        $release = $graph->snapshot($a);
        $this->assertPrerequisitesDenied($guard, $learner, $release);

        $url = self::LIST.$a.'/prerequisite-overrides/'.$learner->id;
        $grant = ['expected_version' => 1, 'decision' => 'grant', 'reason' => 'Approved placement review'];
        $this->postJson($url, $grant)->assertForbidden();
        Gate::define(CoursePrerequisiteController::OVERRIDE, fn (User $actor, string $courseId, string $learnerId): bool => $actor->id === $this->actor->id
            && $courseId === $a && $learnerId === $learner->id);
        $this->getJson(self::LIST.$a.'/prerequisite-overrides/'.$other->id)->assertForbidden();
        $this->postJson($url, $grant + ['actor_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('actor_id');
        $this->postJson($url, $grant)->assertCreated()
            ->assertJsonPath('data.actor_id', $this->actor->id)
            ->assertJsonPath('data.prerequisites_version', 1)
            ->assertJsonPath('data.decision', 'grant')
            ->assertJsonPath('data.reason', 'Approved placement review');
        $this->postJson($url, $grant)->assertConflict();
        $guard->assertSatisfied($learner, $release);
        $this->assertPrerequisitesDenied($guard, $other, $release);
        $this->assertPrerequisitesDenied($guard, $learner, $graph->snapshot($unrelated));
        $this->replace($a, 1, [$c])->assertOk();
        $this->assertPrerequisitesDenied($guard, $learner, $graph->snapshot($a));

        $revoke = ['expected_version' => 2, 'decision' => 'revoke', 'reason' => 'Placement review was withdrawn'];
        $this->postJson($url, $revoke)->assertCreated()->assertJsonPath('data.prerequisites_version', 1);
        $this->postJson($url, $revoke)->assertConflict();
        $this->assertPrerequisitesDenied($guard, $learner, $release);
        $this->getJson($url.'?per_page=1')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.decision', 'revoke')->assertJsonPath('meta.total', 2);
        $this->getJson($url.'?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.decision', 'grant');
    }

    public function test_launch_check_uses_only_trusted_completion_evidence_for_all_direct_requirements(): void
    {
        $user = $this->identity(learner: true);
        $target = $this->course();
        $first = $this->course();
        $second = $this->course();
        $graph = app(CoursePrerequisiteGraph::class);
        $snapshot = $graph->replace($target, 0, [$first, $second]);
        $reader = new class($user->id, [$first]) implements TrustedCourseCompletions
        {
            public function __construct(private string $learnerId, public array $completed) {}

            public function hasCompletedAll(string $learnerId, array $courseIds): bool
            {
                return $learnerId === $this->learnerId && array_diff($courseIds, $this->completed) === [];
            }
        };
        $this->app->instance(TrustedCourseCompletions::class, $reader);
        $guard = app(CoursePrerequisiteAccess::class);
        $this->assertPrerequisitesDenied($guard, $user, $snapshot);
        $reader->completed[] = $second;
        $guard->assertSatisfied($user, $snapshot);
        $user->status = 'suspended';
        $this->assertPrerequisitesDenied($guard, $user, $snapshot);
    }

    /** @param list<string> $required */
    private function replace(string $id, int $version, array $required): TestResponse
    {
        return $this->putJson(self::LIST.$id.'/prerequisites', ['expected_version' => $version, 'prerequisite_course_ids' => $required]);
    }

    private function course(string $status = 'draft'): string
    {
        $id = (string) Str::uuid7();
        $this->courses[] = $id;
        DB::connection('pgsql_migrations')->table('biophlo.courses')->insert([
            'id' => $id, 'slug' => 'l05-'.Str::lower((string) Str::ulid()), 'title' => 'L05 fixture course',
            'locale' => 'en', 'status' => $status,
        ]);

        return $id;
    }

    private function identity(bool $learner = false): User
    {
        $id = (string) Str::uuid7();
        $this->users[] = $id;
        $db = DB::connection('pgsql_migrations');
        $db->table('biophlo.users')->insert([
            'id' => $id, 'name' => 'L05 fixture identity', 'email' => Str::lower((string) Str::ulid()).'@example.test',
            'password' => Hash::make(Str::random(32)), 'email_verified_at' => now(),
        ]);
        if ($learner) {
            $roleId = $db->table('biophlo.roles')->where('key', 'learner')->value('id');
            $db->table('biophlo.user_roles')->insert(['user_id' => $id, 'role_id' => $roleId]);
        }

        return User::query()->findOrFail($id);
    }

    private function assertPrerequisitesDenied(CoursePrerequisiteAccess $guard, User $user, CoursePrerequisiteSet $set): void
    {
        try {
            $guard->assertSatisfied($user, $set);
            $this->fail('An ineligible learner passed the prerequisite gate.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }
}
