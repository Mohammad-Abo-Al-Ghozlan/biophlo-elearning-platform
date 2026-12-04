<?php

namespace App\Http\Resources;

use App\Models\Course;
use App\Models\Taxonomy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

final class CourseResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Course $course */
        $course = $this->resource;
        $taxonomies = $course->taxonomies->keyBy(fn (Taxonomy $taxonomy): string => $taxonomy->type->value);
        $data = Arr::only($course->attributesToArray(), ['id', ...$course->getFillable(), 'status', 'created_at', 'updated_at']);

        foreach (Course::TAXONOMY_TYPES as $field => $type) {
            $data[$field] = $taxonomies->get($type->value)?->id;
        }

        return $data;
    }
}
