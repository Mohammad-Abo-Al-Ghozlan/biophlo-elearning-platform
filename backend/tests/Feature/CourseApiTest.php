<?php

namespace Tests\Feature;

use App\Http\Controllers\CourseController;
use App\Http\Middleware\RequireCourseManager;
use App\Http\Middleware\RequireTaxonomyManager;
use App\Models\Course;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class CourseApiTest extends PostgresTestCase
{
    private const ENDPOINT = '/api/v1/admin/courses';

    private ?string $prefix = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix = 'l01-'.bin2hex(random_bytes(5)).'-';
        $this->actingAs(new GenericUser(['id' => 'l01-manager']));
        foreach ([RequireCourseManager::ABILITY, RequireTaxonomyManager::ABILITY] as $ability) {
            Gate::define($ability, fn (GenericUser $user): bool => $user->id === 'l01-manager');
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->prefix !== null) {
                DB::table('biophlo.courses')->where('slug', 'like', $this->prefix.'%')->delete();
                DB::table('biophlo.taxonomies')->where('slug', 'like', $this->prefix.'%')->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_manager_can_create_list_read_edit_and_delete_a_draft(): void
    {
        $instructor = $this->fixtureUser('instructor')->id;
        Gate::define(
            CourseController::ASSIGN_INSTRUCTOR,
            fn (GenericUser $user, string $id, Course $course): bool => $user->id === 'l01-manager' && $id === $instructor,
        );
        $subject = $this->taxonomy('subjects', 'subject');
        $replacement = $this->taxonomy('subjects', 'replacement');
        $grade = $this->taxonomy('grades', 'grade');

        $id = $this->postJson(self::ENDPOINT, $this->draft('first') + [
            'objectives' => ['Identify cell structures'],
            'requirements' => ['Introductory biology'],
            'instructor_id' => $instructor,
            'subject_id' => $subject,
            'grade_id' => $grade,
            'enrollment_opens_at' => '2026-12-04T10:00:00+02:00',
            'enrollment_closes_at' => '2026-12-05T08:00:00Z',
            'seat_limit' => 20,
            'meta_title' => 'Course SEO title',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.visibility', 'private')
            ->assertJsonPath('data.enrollment_opens_at', '2026-12-04T08:00:00.000000Z')
            ->assertJsonPath('data.instructor_id', $instructor)
            ->assertJsonPath('data.objectives.0', 'Identify cell structures')
            ->assertJsonPath('data.meta_title', 'Course SEO title')
            ->assertJsonPath('data.subject_id', $subject)
            ->json('data.id');
        $item = self::ENDPOINT.'/'.$id;

        $this->getJson(self::ENDPOINT.'?per_page=1')->assertOk()
            ->assertJsonPath('meta', ['page' => 1, 'per_page' => 1, 'total' => 1])
            ->assertJsonPath('data.0.id', $id);
        $this->getJson($item)->assertOk()->assertJsonPath('data.grade_id', $grade);
        $this->patchJson($item, ['title' => 'Revised title', 'subject_id' => $replacement, 'grade_id' => null])
            ->assertOk()
            ->assertJsonPath('data.title', 'Revised title')
            ->assertJsonPath('data.subject_id', $replacement)
            ->assertJsonPath('data.grade_id', null)
            ->assertJsonPath('data.instructor_id', $instructor)
            ->assertJsonPath('data.requirements.0', 'Introductory biology');
        $this->patchJson($item, ['enrollment_opens_at' => '2026-12-05T08:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors('enrollment_closes_at');
        $this->deleteJson($item)->assertNoContent();
        $this->getJson($item)->assertNotFound();
        $this->assertDatabaseMissing('biophlo.course_taxonomies', ['course_id' => $id]);
    }

    public function test_duplicate_slugs_and_invalid_assignments_leave_the_draft_consistent(): void
    {
        $category = $this->taxonomy('categories', 'category');
        $archived = $this->taxonomy('subjects', 'archived', false);
        $this->postJson(self::ENDPOINT, $this->draft('first'))->assertCreated();
        $this->postJson(self::ENDPOINT, $this->draft('first'))->assertUnprocessable()->assertJsonValidationErrors('slug');

        $id = $this->postJson(self::ENDPOINT, $this->draft('second'))->assertCreated()->json('data.id');
        $item = self::ENDPOINT.'/'.$id;
        $this->patchJson($item, ['slug' => $this->prefix.'first'])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');

        foreach ([$category, $archived, (string) Str::uuid7()] as $invalidSubject) {
            $this->patchJson($item, ['title' => 'Should roll back', 'subject_id' => $invalidSubject])
                ->assertUnprocessable()->assertJsonValidationErrors('subject_id');
        }
        $this->patchJson($item, ['instructor_id' => (string) Str::uuid7()])
            ->assertUnprocessable()->assertJsonValidationErrors('instructor_id');
        $this->getJson($item)->assertOk()->assertJsonPath('data.title', 'Course second')
            ->assertJsonPath('data.slug', $this->prefix.'second')
            ->assertJsonPath('data.subject_id', null);
    }

    public function test_taxonomy_references_survive_archive_and_prevent_deletion(): void
    {
        $subject = $this->taxonomy('subjects', 'subject');
        $taxonomy = '/api/v1/admin/taxonomies/subjects/'.$subject;
        $id = $this->postJson(self::ENDPOINT, $this->draft('first') + ['subject_id' => $subject])
            ->assertCreated()->json('data.id');

        $this->deleteJson($taxonomy)->assertConflict();
        $this->patchJson($taxonomy, ['is_active' => false])->assertOk();
        $this->patchJson(self::ENDPOINT.'/'.$id, ['title' => 'Still usable', 'subject_id' => $subject])
            ->assertOk()->assertJsonPath('data.subject_id', $subject);
        $this->patchJson(self::ENDPOINT.'/'.$id, ['subject_id' => null])->assertOk();
        $this->deleteJson($taxonomy)->assertNoContent();
    }

    public function test_metadata_routes_cannot_publish_or_mutate_published_courses(): void
    {
        $this->postJson(self::ENDPOINT, $this->draft('first') + ['status' => 'published'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $id = $this->postJson(self::ENDPOINT, $this->draft('first'))->assertCreated()->json('data.id');
        $item = self::ENDPOINT.'/'.$id;
        $this->patchJson($item, ['status' => null, 'publish_at' => '2026-12-05T08:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status', 'publish_at']);

        try {
            DB::table('biophlo.courses')->where('id', $id)->update(['status' => 'published']);
            $this->fail('The runtime database role can change publication status.');
        } catch (QueryException $exception) {
            $this->assertSame('42501', (string) $exception->getCode());
        }

        // Simulate a release owned by the later publication task.
        DB::connection('pgsql_migrations')->table('biophlo.courses')->where('id', $id)->update(['status' => 'published']);
        $this->patchJson($item, ['title' => 'Cannot edit'])->assertConflict();
        $this->deleteJson($item)->assertConflict();
        $this->getJson($item)->assertOk()->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.title', 'Course first');
    }

    /** @return array{title: string, slug: string, locale: string} */
    private function draft(string $suffix): array
    {
        return ['title' => 'Course '.$suffix, 'slug' => $this->prefix.$suffix, 'locale' => 'en'];
    }

    private function taxonomy(string $type, string $suffix, bool $active = true): string
    {
        $id = (string) Str::uuid7();
        DB::table('biophlo.taxonomies')->insert([
            'id' => $id,
            'type' => $type,
            'slug' => $this->prefix.$suffix,
            'name' => ucfirst($suffix),
            'is_active' => $active,
        ]);

        return $id;
    }
}
