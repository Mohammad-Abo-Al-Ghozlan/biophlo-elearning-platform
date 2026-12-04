<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireCourseManager;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CourseAuthorizationTest extends TestCase
{
    #[DataProvider('adminRoutes')]
    public function test_admin_routes_deny_access_without_a_course_grant(string $method, string $path): void
    {
        $this->call($method, $path)->assertUnauthorized();

        $this->actingAs(new GenericUser(['id' => 'learner']));
        $this->json($method, $path)->assertForbidden();

        Gate::define(RequireCourseManager::ABILITY, fn (GenericUser $user): bool => $user->id === 'manager');
        $this->json($method, $path, ['role' => 'admin'], ['X-Role' => 'admin'])->assertForbidden();
    }

    /** @return array<string, array{string, string}> */
    public static function adminRoutes(): array
    {
        $list = '/api/v1/admin/courses';
        $item = $list.'/a1d739d8-ce37-47d3-81fe-292d64bea720';
        $modules = $item.'/modules';
        $moduleId = 'a1d739d8-ce37-47d3-81fe-292d64bea721';
        $lessons = '/api/v1/admin/modules/'.$moduleId.'/lessons';
        $lesson = $lessons.'/a1d739d8-ce37-47d3-81fe-292d64bea722';

        return [
            'list' => ['GET', $list],
            'create' => ['POST', $list],
            'read' => ['GET', $item],
            'edit' => ['PATCH', $item],
            'delete' => ['DELETE', $item],
            'read outline' => ['GET', $item.'/outline'],
            'replace outline' => ['PUT', $item.'/outline'],
            'list modules' => ['GET', $modules],
            'create module' => ['POST', $modules],
            'read module' => ['GET', $modules.'/'.$moduleId],
            'update module' => ['PATCH', $modules.'/'.$moduleId],
            'delete module' => ['DELETE', $modules.'/'.$moduleId],
            'list lessons' => ['GET', $lessons],
            'create lesson' => ['POST', $lessons],
            'read lesson' => ['GET', $lesson],
            'update lesson' => ['PATCH', $lesson],
            'delete lesson' => ['DELETE', $lesson],
        ];
    }
}
