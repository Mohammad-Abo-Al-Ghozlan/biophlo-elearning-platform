<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseModule;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CourseOutline
{
    /**
     * @template TResult
     *
     * @param  Closure(Course): TResult  $edit
     * @return TResult
     */
    public function edit(string $courseId, Closure $edit): mixed
    {
        return DB::transaction(function () use ($courseId, $edit): mixed {
            // Use the same course lock as L01 metadata writes and deletion.
            $course = Course::query()->lockForUpdate()->findOrFail($courseId);
            abort_if($course->status !== 'draft', 409, 'Only draft course outlines can be edited.');

            $result = $edit($course);
            $course->increment('outline_version');

            return $result;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $modules
     */
    public function replace(string $courseId, int $version, array $modules): Course
    {
        return $this->edit($courseId, function (Course $course) use ($version, $modules): Course {
            abort_if($course->outline_version !== $version, 409, 'This outline has changed. Reload it before saving.');

            $this->validatePositions($modules, 'modules');
            $existing = $course->modules()->with('lessons')->get()->keyBy('id');
            foreach ($modules as $index => $fields) {
                $module = isset($fields['id'])
                    ? $existing->pull(strtolower($fields['id']))
                    : $course->modules()->make();
                if ($module === null) {
                    throw ValidationException::withMessages(["modules.$index.id" => 'Use each module ID from this course at most once.']);
                }

                $module->fill(Arr::only($fields + ['description' => null], $module->getFillable()));
                $module->position = (int) $fields['position'];
                $module->save();

                $this->replaceLessons($module, $fields['lessons'], "modules.$index.lessons");
            }

            if ($existing->isNotEmpty()) {
                $course->modules()->reorder()->whereKey($existing->keys()->all())->delete();
            }

            return $course->load('modules.lessons');
        });
    }

    public function validatePreview(CourseModule $module, CourseLesson $lesson, string $field = 'preview_enabled'): void
    {
        if ($lesson->preview_enabled && ($module->position !== 1 || $lesson->position !== 1)) {
            throw ValidationException::withMessages([$field => 'Only the first lesson of the first module can be selected for preview.']);
        }
    }

    /** @param list<array<string, mixed>> $lessons */
    private function replaceLessons(CourseModule $module, array $lessons, string $path): void
    {
        $this->validatePositions($lessons, $path);
        $existing = $module->lessons->keyBy('id');
        foreach ($lessons as $index => $fields) {
            $lesson = isset($fields['id'])
                ? $existing->pull(strtolower($fields['id']))
                : $module->lessons()->make();
            if ($lesson === null) {
                throw ValidationException::withMessages(["$path.$index.id" => 'Use each lesson ID from this module at most once.']);
            }

            $lesson->fill(Arr::only($fields + ['duration_seconds' => null, 'preview_enabled' => false], $lesson->getFillable()));
            $lesson->position = (int) $fields['position'];
            $this->validatePreview($module, $lesson, "$path.$index.preview_enabled");
            $lesson->save();
        }

        if ($existing->isNotEmpty()) {
            $module->lessons()->reorder()->whereKey($existing->keys()->all())->delete();
        }
    }

    /** @param list<array<string, mixed>> $items */
    private function validatePositions(array $items, string $path): void
    {
        $positions = array_map(fn (array $item): int => (int) $item['position'], $items);
        sort($positions, SORT_NUMERIC);
        if ($positions !== [] && $positions !== range(1, count($positions))) {
            throw ValidationException::withMessages([$path => 'Positions must be consecutive and start at 1.']);
        }
    }
}
