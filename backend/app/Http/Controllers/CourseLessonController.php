<?php

namespace App\Http\Controllers;

use App\Http\Requests\CourseOutlineRequest;
use App\Http\Resources\CourseLessonResource;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseModule;
use App\Services\CourseOutline;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

final class CourseLessonController
{
    public function __construct(private readonly CourseOutline $outline) {}

    public function index(string $moduleId): AnonymousResourceCollection
    {
        $module = CourseModule::query()->findOrFail($moduleId);

        return CourseLessonResource::collection($module->lessons()->get());
    }

    public function show(string $moduleId, string $lessonId): CourseLessonResource
    {
        $module = CourseModule::query()->findOrFail($moduleId);

        return new CourseLessonResource($module->lessons()->findOrFail($lessonId));
    }

    public function store(CourseOutlineRequest $request, string $moduleId): JsonResponse
    {
        $lesson = $this->edit($moduleId, function (CourseModule $module) use ($request): CourseLesson {
            $position = $module->lessons()->reorder()->count() + 1;
            if ($position > CourseOutlineRequest::MAX_SIBLINGS) {
                throw ValidationException::withMessages(['lessons' => 'This module has reached its lesson limit.']);
            }

            $lesson = $module->lessons()->make($request->validated());
            $lesson->position = $position;
            $this->outline->validatePreview($module, $lesson);
            $lesson->save();

            return $lesson;
        });

        return (new CourseLessonResource($lesson))->response()->setStatusCode(201);
    }

    public function update(CourseOutlineRequest $request, string $moduleId, string $lessonId): CourseLessonResource
    {
        $lesson = $this->edit($moduleId, function (CourseModule $module) use ($request, $lessonId): CourseLesson {
            $lesson = $module->lessons()->findOrFail($lessonId);
            $lesson->fill($request->validated());
            $this->outline->validatePreview($module, $lesson);
            $lesson->save();

            return $lesson;
        });

        return new CourseLessonResource($lesson);
    }

    public function destroy(string $moduleId, string $lessonId): Response
    {
        $this->edit($moduleId, function (CourseModule $module) use ($lessonId): void {
            $lesson = $module->lessons()->findOrFail($lessonId);
            $lesson->delete();
            $module->lessons()->reorder()->where('position', '>', $lesson->position)->decrement('position');
        });

        return response()->noContent();
    }

    /**
     * @template TResult
     *
     * @param  Closure(CourseModule): TResult  $edit
     * @return TResult
     */
    private function edit(string $moduleId, Closure $edit): mixed
    {
        $courseId = CourseModule::query()->findOrFail($moduleId)->course_id;

        return $this->outline->edit($courseId, fn (Course $course): mixed => $edit($course->modules()->findOrFail($moduleId)));
    }
}
