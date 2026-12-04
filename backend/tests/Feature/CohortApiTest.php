<?php

namespace Tests\Feature;

use App\Http\Controllers\CohortController;
use App\Http\Middleware\RequireCohortAccess;
use App\Models\Cohort;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class CohortApiTest extends PostgresTestCase
{
    private const PATH = '/api/v1/admin/cohorts';

    private ?string $prefix = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix = 'l06-'.bin2hex(random_bytes(5)).'-';
        $this->actingAs(new GenericUser(['id' => 'cohort-manager']));
        Gate::define(RequireCohortAccess::MANAGE, fn (GenericUser $user): bool => $user->id === 'cohort-manager');
    }

    protected function tearDown(): void
    {
        try {
            if ($this->prefix !== null) {
                DB::table('biophlo.cohorts')->where('name', 'like', $this->prefix.'%')->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_cohort_metadata_crud_validates_status_and_the_combined_date_window(): void
    {
        $this->postJson(self::PATH, ['name' => 'Example', 'status' => 'unknown'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $id = $this->postJson(self::PATH, [
            'name' => $this->prefix.'A',
            'description' => 'Winter group',
            'starts_at' => '2026-12-04T10:00:00+02:00',
            'ends_at' => '2026-12-05T08:00:00Z',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.starts_at', '2026-12-04T08:00:00.000000Z')
            ->json('data.id');
        $other = $this->create('B');
        $item = self::PATH.'/'.$id;

        $this->getJson(self::PATH.'?per_page=1')->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('meta', ['page' => 1, 'per_page' => 1, 'total' => 2]);
        $this->getJson(self::PATH.'?page=2&per_page=1')->assertOk()->assertJsonPath('data.0.id', $other);
        $this->getJson($item)->assertOk()->assertJsonPath('data.description', 'Winter group');
        $this->patchJson($item, ['starts_at' => '2026-12-05T08:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $this->patchJson($item, ['status' => 'active', 'ends_at' => null])->assertOk()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.ends_at', null)
            ->assertJsonPath('data.starts_at', '2026-12-04T08:00:00.000000Z');
        $this->deleteJson($item)->assertNoContent();
        $this->getJson($item)->assertNotFound();
    }

    public function test_bulk_add_is_validated_atomically_and_retries_preserve_the_same_membership(): void
    {
        $id = $this->create('bulk');
        $path = $this->members($id);
        $allowed = $this->fixtureUser()->id;
        $invalid = (string) Str::uuid7();

        $this->postJson($path, ['learner_ids' => [$allowed]])->assertUnprocessable()->assertJsonValidationErrors('learner_ids.0');
        Gate::define(CohortController::ASSIGN_LEARNER,
            fn (GenericUser $user, string $learnerId, Cohort $cohort): bool => $learnerId === $allowed && $cohort->id === $id);

        $this->postJson($path, ['learner_ids' => ['invalid']])->assertUnprocessable()->assertJsonValidationErrors('learner_ids.0');
        $this->postJson($path, ['learner_ids' => [$allowed, strtoupper($allowed)]])
            ->assertUnprocessable()->assertJsonValidationErrors(['learner_ids.0', 'learner_ids.1']);
        $this->postJson($path, ['learner_ids' => [$allowed, $invalid]])
            ->assertUnprocessable()->assertJsonValidationErrors('learner_ids.1');
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'data');

        $first = $this->postJson($path, ['learner_ids' => [$allowed]])->assertOk()
            ->assertJsonPath('data.0.learner_id', $allowed)
            ->assertJsonPath('data.0.cohort_id', $id)
            ->json('data');
        $this->postJson($path, ['learner_ids' => [strtoupper($allowed)]])
            ->assertOk()->assertJsonPath('data', $first);
        $this->getJson($path)->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertDatabaseCount('biophlo.cohort_members', 1);
    }

    public function test_assigned_staff_can_manage_an_assigned_roster_only(): void
    {
        $assigned = $this->create('assigned');
        $other = $this->create('other');
        $learner = $this->fixtureUser()->id;
        $secondLearner = $this->fixtureUser()->id;
        foreach ([RequireCohortAccess::VIEW, RequireCohortAccess::MANAGE_MEMBERS] as $ability) {
            Gate::define($ability, fn (GenericUser $user, string $id): bool => $user->id === 'cohort-staff' && $id === $assigned);
        }
        Gate::define(CohortController::ASSIGN_LEARNER, fn (GenericUser $user, string $id): bool => in_array($id, [$learner, $secondLearner], true));
        $this->postJson($this->members($other), ['learner_ids' => [$learner]])->assertOk();

        $this->actingAs(new GenericUser(['id' => 'cohort-staff']));
        $this->getJson(self::PATH)->assertForbidden();
        $this->patchJson(self::PATH.'/'.$assigned, ['name' => 'Unauthorized'])->assertForbidden();
        $this->getJson(self::PATH.'/'.$assigned)->assertOk();
        $this->getJson($this->members($other))->assertForbidden();
        $this->postJson($this->members($other), ['learner_ids' => [$secondLearner]])->assertForbidden();
        $this->deleteJson($this->members($other).'/'.$learner)->assertForbidden();
        $this->postJson($this->members($assigned), ['learner_ids' => [$learner, $secondLearner]])->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($this->members($assigned).'?per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2);
        $this->deleteJson($this->members($assigned).'/'.$learner)->assertNoContent();
        $this->deleteJson($this->members($assigned).'/'.$learner)->assertNotFound();
        $this->assertDatabaseHas('biophlo.cohort_members', ['cohort_id' => $other, 'learner_id' => $learner]);
    }

    public function test_archived_rosters_are_read_only_and_cohort_deletion_cascades(): void
    {
        $id = $this->create('archive');
        $learner = $this->fixtureUser()->id;
        $path = $this->members($id);
        Gate::define(CohortController::ASSIGN_LEARNER, fn (GenericUser $user, string $candidate): bool => $candidate === $learner);
        $this->postJson($path, ['learner_ids' => [$learner]])->assertOk();
        $this->patchJson(self::PATH.'/'.$id, ['status' => 'archived'])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data');
        $this->postJson($path, ['learner_ids' => [$learner]])->assertConflict();
        $this->deleteJson($path.'/'.$learner)->assertConflict();
        $this->deleteJson(self::PATH.'/'.$id)->assertNoContent();
        $this->assertDatabaseMissing('biophlo.cohort_members', ['cohort_id' => $id]);
    }

    private function create(string $suffix): string
    {
        return $this->postJson(self::PATH, ['name' => $this->prefix.$suffix])->assertCreated()->json('data.id');
    }

    private function members(string $cohort): string
    {
        return self::PATH.'/'.$cohort.'/members';
    }
}
