<?php

namespace App\Http\Requests;

use App\Models\CourseLesson;
use Illuminate\Foundation\Http\FormRequest;

final class CourseOutlineRequest extends FormRequest
{
    public const MAX_SIBLINGS = 50;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        if ($this->routeIs('admin.courses.outline.replace')) {
            $position = ['required', 'integer', 'between:1,'.self::MAX_SIBLINGS];
            $items = ['present', 'array', 'list', 'max:'.self::MAX_SIBLINGS];

            return [
                'version' => ['required', 'integer', 'min:0'],
                'modules' => $items,
                'modules.*' => ['array:id,title,description,position,lessons'],
                'modules.*.id' => ['sometimes', 'uuid'],
                'modules.*.title' => self::titleRules(true),
                'modules.*.description' => self::descriptionRules(),
                'modules.*.position' => $position,
                'modules.*.lessons' => $items,
                'modules.*.lessons.*' => ['array:id,title,type,duration_seconds,preview_enabled,position'],
                'modules.*.lessons.*.id' => ['sometimes', 'uuid'],
                'modules.*.lessons.*.title' => self::titleRules(true),
                'modules.*.lessons.*.type' => self::typeRules(true),
                'modules.*.lessons.*.duration_seconds' => self::durationRules(),
                'modules.*.lessons.*.preview_enabled' => ['sometimes', 'required', 'boolean'],
                'modules.*.lessons.*.position' => $position,
            ];
        }

        $create = $this->isMethod('POST');
        $fields = [
            'id' => ['missing'],
            'position' => ['missing'],
            'course_id' => ['missing'],
            'module_id' => ['missing'],
            'title' => self::titleRules($create),
        ];

        return $this->routeIs('admin.modules.lessons.*')
            ? $fields + [
                'type' => self::typeRules($create),
                'duration_seconds' => self::durationRules(),
                'preview_enabled' => ['sometimes', 'required', 'boolean'],
            ]
            : $fields + ['description' => self::descriptionRules()];
    }

    /** @return list<string> */
    private static function titleRules(bool $required): array
    {
        return [...($required ? ['required'] : ['sometimes', 'required']), 'string', 'max:160', 'not_regex:/\x00/'];
    }

    /** @return list<string> */
    private static function typeRules(bool $required): array
    {
        return [...($required ? ['required'] : ['sometimes', 'required']), 'in:'.implode(',', CourseLesson::TYPES)];
    }

    /** @return list<string> */
    private static function durationRules(): array
    {
        return ['sometimes', 'nullable', 'integer', 'between:0,2147483647'];
    }

    /** @return list<string> */
    private static function descriptionRules(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:5000', 'not_regex:/\x00/'];
    }
}
