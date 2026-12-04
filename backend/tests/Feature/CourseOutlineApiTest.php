<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireCourseManager;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class CourseOutlineApiTest extends PostgresTestCase
{
    private ?string $prefix = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix = 'l02-'.bin2hex(random_bytes(5)).'-';
        $this->actingAs(new GenericUser(['id' => 'l02-manager']));
        Gate::define(RequireCourseManager::ABILITY, fn (GenericUser $user): bool => $user->id === 'l02-manager');
    }

    protected function tearDown(): void
    {
        try {
            if ($this->prefix !== null) {
                DB::table('biophlo.courses')->where('slug', 'like', $this->prefix.'%')->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_replacing_the_outline_can_swap_both_module_and_lesson_positions(): void
    {
        $path = $this->course('reorder').'/outline';
        $this->getJson($path)->assertOk()->assertJsonPath('data.version', 0)->assertJsonCount(0, 'data.modules');

        $initial = $this->putJson($path, ['version' => 0, 'modules' => [
            ['title' => 'Practice', 'position' => 2, 'lessons' => [
                ['title' => 'Exercises', 'position' => 1, 'type' => 'quiz'],
                ['title' => 'Reading', 'position' => 2, 'type' => 'article'],
            ]],
            ['title' => 'Introduction', 'position' => 1, 'lessons' => [
                ['title' => 'Welcome', 'position' => 1, 'type' => 'video', 'duration_seconds' => 90, 'preview_enabled' => true],
            ]],
        ]])->assertOk()->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.modules.0.title', 'Introduction')
            ->assertJsonPath('data.modules.0.lessons.0.preview_enabled', true)
            ->assertJsonPath('data.modules.0.lessons.0.duration_seconds', 90);

        [$intro, $practice] = $initial->json('data.modules');
        $intro['position'] = 2;
        $intro['lessons'][0]['preview_enabled'] = false;
        $practice['position'] = 1;
        $practice['lessons'][0]['position'] = 2;
        $practice['lessons'][1]['position'] = 1;
        $practice['lessons'][1]['preview_enabled'] = true;

        $this->putJson($path, ['version' => 1, 'modules' => [$intro, $practice]])
            ->assertOk()->assertJsonPath('data.version', 2);
        $this->getJson($path)->assertOk()->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.modules.0.id', $practice['id'])
            ->assertJsonPath('data.modules.0.lessons.0.id', $practice['lessons'][1]['id'])
            ->assertJsonPath('data.modules.0.lessons.0.preview_enabled', true)
            ->assertJsonPath('data.modules.0.lessons.1.id', $practice['lessons'][0]['id'])
            ->assertJsonPath('data.modules.1.id', $intro['id']);

        $this->putJson($path, ['version' => 1, 'modules' => []])->assertConflict();
        $this->getJson($path)->assertOk()->assertJsonCount(2, 'data.modules');
        $this->putJson($path, ['version' => 2, 'modules' => []])
            ->assertOk()->assertJsonPath('data.version', 3)->assertJsonCount(0, 'data.modules');
        $this->getJson($this->lessons($practice['id']))->assertNotFound();
    }

    public function test_module_and_lesson_crud_appends_and_compacts_positions(): void
    {
        $course = $this->course('crud');
        $modules = $course.'/modules';
        $first = $this->postJson($modules, ['title' => 'Overview'])->assertCreated()->assertJsonPath('data.position', 1)->json('data.id');
        $second = $this->postJson($modules, ['title' => 'Practice'])->assertCreated()->assertJsonPath('data.position', 2)->json('data.id');
        $this->patchJson($modules.'/'.$second, ['description' => 'Apply the concepts.'])->assertOk()
            ->assertJsonPath('data.description', 'Apply the concepts.');

        $lessons = $this->lessons($second);
        $firstLesson = $this->postJson($lessons, ['title' => 'Example', 'type' => 'article'])
            ->assertCreated()->assertJsonPath('data.position', 1)->json('data.id');
        $secondLesson = $this->postJson($lessons, ['title' => 'Apply', 'type' => 'assignment'])
            ->assertCreated()->assertJsonPath('data.position', 2)->json('data.id');

        $this->deleteJson($lessons.'/'.$firstLesson)->assertNoContent();
        $this->getJson($lessons)->assertOk()->assertJsonPath('data.0.id', $secondLesson)->assertJsonPath('data.0.position', 1);
        $this->deleteJson($modules.'/'.$first)->assertNoContent();
        $this->getJson($modules)->assertOk()->assertJsonPath('data.0.id', $second)->assertJsonPath('data.0.position', 1);
        $this->getJson($modules.'/'.$second)->assertOk()->assertJsonPath('data.position', 1);
        $this->patchJson($lessons.'/'.$secondLesson, ['duration_seconds' => 120, 'preview_enabled' => true])
            ->assertOk()->assertJsonPath('data.preview_enabled', true);
        $this->getJson($lessons.'/'.$secondLesson)->assertOk()->assertJsonPath('data.duration_seconds', 120);

        $this->deleteJson($course)->assertNoContent();
        $this->getJson($lessons)->assertNotFound();
    }

    public function test_foreign_module_and_lesson_ids_cannot_be_read_or_written(): void
    {
        $course = $this->course('own');
        $other = $this->course('foreign');
        $ownModule = $this->postJson($course.'/modules', ['title' => 'Own module'])->assertCreated()->json('data.id');
        $foreignModule = $this->postJson($other.'/modules', ['title' => 'Foreign module'])->assertCreated()->json('data.id');
        $foreignLesson = $this->postJson($this->lessons($foreignModule), ['title' => 'Foreign lesson', 'type' => 'article'])
            ->assertCreated()->json('data.id');
        $moduleUnderWrongCourse = $course.'/modules/'.$foreignModule;
        $lessonUnderWrongModule = $this->lessons($ownModule).'/'.$foreignLesson;

        foreach ([$moduleUnderWrongCourse, $lessonUnderWrongModule] as $path) {
            $this->getJson($path)->assertNotFound();
            $this->patchJson($path, ['title' => 'Wrong parent'])->assertNotFound();
            $this->deleteJson($path)->assertNotFound();
        }

        $outline = $course.'/outline';
        $this->putJson($outline, ['version' => 1, 'modules' => [
            ['id' => $foreignModule, 'title' => 'Foreign', 'position' => 1, 'lessons' => []],
        ]])->assertUnprocessable()->assertJsonValidationErrors('modules.0.id');
        $this->putJson($outline, ['version' => 1, 'modules' => [
            ['id' => $ownModule, 'title' => 'Must roll back', 'position' => 1, 'lessons' => [
                ['id' => $foreignLesson, 'title' => 'Foreign', 'type' => 'article', 'position' => 1],
            ]],
        ]])->assertUnprocessable()->assertJsonValidationErrors('modules.0.lessons.0.id');
        $this->getJson($outline)->assertOk()->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.modules.0.title', 'Own module');
    }

    public function test_preview_position_type_and_duration_are_validated(): void
    {
        $course = $this->course('validation');
        $first = $this->postJson($course.'/modules', ['title' => 'First'])->assertCreated()->json('data.id');
        $second = $this->postJson($course.'/modules', ['title' => 'Second'])->assertCreated()->json('data.id');
        $lesson = ['title' => 'Preview', 'type' => 'video', 'preview_enabled' => true];

        $this->postJson($this->lessons($first), $lesson)->assertCreated();
        $this->postJson($this->lessons($first), $lesson)->assertUnprocessable()->assertJsonValidationErrors('preview_enabled');
        $this->postJson($this->lessons($second), $lesson)->assertUnprocessable()->assertJsonValidationErrors('preview_enabled');
        $this->postJson($this->lessons($first), ['title' => 'Bad lesson', 'type' => 'other', 'duration_seconds' => -1])
            ->assertUnprocessable()->assertJsonValidationErrors(['type', 'duration_seconds']);

        $outline = $course.'/outline';
        $this->putJson($outline, ['version' => 3, 'modules' => [
            ['id' => $first, 'title' => 'Out of sequence', 'position' => 2, 'lessons' => []],
        ]])->assertUnprocessable()->assertJsonValidationErrors('modules');
        $modules = $this->getJson($outline)->assertOk()->json('data.modules');
        $modules[0]['position'] = 2;
        $modules[1]['position'] = 1;
        $this->putJson($outline, ['version' => 3, 'modules' => $modules])
            ->assertUnprocessable()->assertJsonValidationErrors('modules.0.lessons.0.preview_enabled');
        $this->getJson($outline)->assertOk()->assertJsonPath('data.version', 3)
            ->assertJsonPath('data.modules.0.id', $first);
    }

    public function test_published_outlines_are_readable_and_protected_from_edits(): void
    {
        $course = $this->course('published');
        $module = $this->postJson($course.'/modules', ['title' => 'Module'])->assertCreated()->json('data.id');
        DB::connection('pgsql_migrations')->table('biophlo.courses')
            ->where('id', basename($course))->update(['status' => 'published']);

        $this->getJson($course.'/outline')->assertOk()->assertJsonPath('data.modules.0.id', $module);
        $this->putJson($course.'/outline', ['version' => 1, 'modules' => []])->assertConflict();
        $this->deleteJson($course.'/modules/'.$module)->assertConflict();
        $this->postJson($this->lessons($module), ['title' => 'Lesson', 'type' => 'video'])->assertConflict();
    }

    private function course(string $suffix): string
    {
        $path = '/api/v1/admin/courses';
        $id = $this->postJson($path, [
            'title' => 'Course '.$suffix,
            'slug' => $this->prefix.$suffix,
            'locale' => 'en',
        ])->assertCreated()->json('data.id');

        return $path.'/'.$id;
    }

    private function lessons(string $moduleId): string
    {
        return '/api/v1/admin/modules/'.$moduleId.'/lessons';
    }
}
