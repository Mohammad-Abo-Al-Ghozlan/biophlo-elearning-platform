<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class PublicationAndAccessTest extends PostgresTestCase
{
    private const COURSES = '/api/v1/admin/courses';

    /** @var list<string> */
    private array $created = [];

    protected function tearDown(): void
    {
        try {
            if ($this->created !== []) {
                $db = DB::connection('pgsql_migrations');
                $db->table('biophlo.courses')->whereIn('id', $this->created)
                    ->update(['current_version_id' => null, 'status' => 'draft', 'scheduled_publish_at' => null, 'scheduled_by' => null]);
                $db->table('biophlo.course_versions')->whereIn('course_id', $this->created)->delete();
                $db->table('biophlo.courses')->whereIn('id', $this->created)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_instructors_are_scoped_and_cannot_change_assignments_or_publish(): void
    {
        $admin = $this->fixtureUser('admin');
        $first = $this->fixtureUser('instructor');
        $second = $this->fixtureUser('instructor');
        $student = $this->fixtureUser();
        $this->actingAs($admin);
        $a = $this->course($first);
        $b = $this->course($second);
        $module = $this->postJson(self::COURSES.'/'.$b.'/modules', ['title' => 'Private Outline'])->assertCreated()->json('data.id');

        $this->actingAs($first);
        $this->getJson(self::COURSES)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $a);
        $this->patchJson(self::COURSES.'/'.$a, ['title' => 'Edited by assigned instructor'])->assertOk();
        $this->patchJson(self::COURSES.'/'.$a, ['instructor_id' => null])->assertUnprocessable();
        $this->getJson(self::COURSES.'/'.$b)->assertForbidden();
        $this->postJson('/api/v1/admin/modules/'.$module.'/lessons', ['title' => 'Scope fixture', 'type' => 'article'])->assertForbidden();
        $this->postJson(self::COURSES.'/'.$a.'/publish')->assertForbidden();
        $this->postJson(self::COURSES, ['title' => 'No new courses'])->assertForbidden();

        $this->actingAs($student);
        $this->getJson(self::COURSES, ['X-Role' => 'owner'])->assertForbidden();
    }

    public function test_course_versions_and_scheduled_publication_are_idempotent(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
        $id = $this->course();
        $route = self::COURSES.'/'.$id;
        $this->postJson($route.'/publish')->assertUnprocessable()->assertJsonValidationErrors('outline');
        $module = $this->postJson($route.'/modules', ['title' => 'Module one'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/modules/'.$module.'/lessons', ['title' => 'Lesson one', 'type' => 'article'])->assertCreated();

        $this->postJson($route.'/publish', ['action' => 'review'])->assertOk()->assertJsonPath('data.status', 'review');
        $date = now()->addMinutes(2)->toIso8601String();
        $this->postJson($route.'/publish', ['action' => 'schedule', 'publish_at' => $date])->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->artisan('courses:publish-due')->assertSuccessful();
        $this->assertDatabaseMissing('biophlo.course_versions', ['course_id' => $id]);
        $this->travel(3)->minutes();
        $this->artisan('courses:publish-due')->assertSuccessful();
        $this->artisan('courses:publish-due')->assertSuccessful();
        $this->assertDatabaseHas('biophlo.courses', ['id' => $id, 'status' => 'published']);
        $this->getJson($route.'/versions')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.snapshot.modules.0.lessons.0.title', 'Lesson one')
            ->assertJsonPath('data.0.snapshot.prerequisites.version', 0);

        $this->postJson($route.'/publish', ['action' => 'draft'])->assertOk();
        $this->patchJson($route, ['title' => 'Updated course'])->assertOk();
        $this->postJson($route.'/publish')->assertOk()->assertJsonPath('data.status', 'published');
        $this->postJson($route.'/publish')->assertOk();
        $this->getJson($route.'/versions')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.snapshot.course.title', 'Updated course')
            ->assertJsonPath('data.1.snapshot.course.title', 'Publication fixture');
    }

    public function test_postgres_guards_the_final_active_owner(): void
    {
        $owner = $this->fixtureUser('admin');
        $db = DB::connection('pgsql_migrations');
        $role = $db->table('biophlo.roles')->where('key', 'owner')->value('id');
        $db->beginTransaction();
        try {
            $db->table('biophlo.user_roles')->insert(['user_id' => $owner->id, 'role_id' => $role]);
            foreach ([
                fn () => $db->table('biophlo.users')->where('id', $owner->id)->update(['status' => 'suspended']),
                fn () => $db->table('biophlo.user_roles')->where('user_id', $owner->id)->where('role_id', $role)->delete(),
            ] as $operation) {
                try {
                    $db->transaction($operation);
                    $this->fail('PostgreSQL allowed removal of the final active owner.');
                } catch (QueryException $error) {
                    $this->assertSame('23514', $error->getCode());
                }
            }
        } finally {
            $db->rollBack();
        }
    }

    private function course(?User $instructor = null): string
    {
        $id = $this->postJson(self::COURSES, [
            'slug' => 'release-'.Str::lower((string) Str::ulid()), 'title' => 'Publication fixture', 'locale' => 'en',
            'short_description' => 'An approved lesson sequence for the fixture course.',
            'instructor_id' => $instructor?->id,
        ])->assertCreated()->json('data.id');
        $this->created[] = $id;

        return $id;
    }
}
