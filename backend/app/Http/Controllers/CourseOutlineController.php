<?php

namespace App\Http\Controllers;

use App\Http\Requests\CourseOutlineRequest;
use App\Http\Resources\CourseModuleResource;
use App\Models\Course;
use App\Models\CourseModule;
use App\Services\CourseOutline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CourseOutlineController
{
    public function __construct(private readonly CourseOutline $outline) {}

    public function show(string $id): JsonResponse
    {
        $course = DB::transaction(fn (): Course => Course::query()->with('modules.lessons')->sharedLock()->findOrFail($id));

        return $this->response($course);
    }

    public function replace(CourseOutlineRequest $request, string $id): JsonResponse
    {
        $course = $this->outline->replace($id, (int) $request->validated('version'), $request->validated('modules'));

        return $this->response($course);
    }

    public function indexModules(string $id): AnonymousResourceCollection
    {
        $course = Course::query()->findOrFail($id);

        return CourseModuleResource::collection($course->modules()->get());
    }

    public function showModule(string $id, string $moduleId): CourseModuleResource
    {
        $course = Course::query()->findOrFail($id);

        return new CourseModuleResource($course->modules()->findOrFail($moduleId));
    }

    public function storeModule(CourseOutlineRequest $request, string $id): JsonResponse
    {
        $module = $this->outline->edit($id, function (Course $course) use ($request): CourseModule {
            $position = $course->modules()->reorder()->count() + 1;
            if ($position > CourseOutlineRequest::MAX_SIBLINGS) {
                throw ValidationException::withMessages(['modules' => 'This course has reached its module limit.']);
            }

            $module = $course->modules()->make($request->validated());
            $module->position = $position;
            $module->save();

            return $module;
        });

        return (new CourseModuleResource($module))->response()->setStatusCode(201);
    }

    public function updateModule(CourseOutlineRequest $request, string $id, string $moduleId): CourseModuleResource
    {
        $module = $this->outline->edit($id, function (Course $course) use ($request, $moduleId): CourseModule {
            $module = $course->modules()->findOrFail($moduleId);
            $module->update($request->validated());

            return $module;
        });

        return new CourseModuleResource($module);
    }

    public function destroyModule(string $id, string $moduleId): Response
    {
        $this->outline->edit($id, function (Course $course) use ($moduleId): void {
            $module = $course->modules()->findOrFail($moduleId);
            $module->delete();
            $course->modules()->reorder()->where('position', '>', $module->position)->decrement('position');
        });

        return response()->noContent();
    }

    private function response(Course $course): JsonResponse
    {
        return response()->json(['data' => [
            'course_id' => $course->id,
            'version' => $course->outline_version,
            'modules' => CourseModuleResource::collection($course->modules),
        ]]);
    }
}
