<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

final class CatalogCourseResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $release = $this->resource;
        /** @var array<string, mixed> $course */
        $course = json_decode($release->course, true, flags: JSON_THROW_ON_ERROR);
        /** @var list<array<string, mixed>> $taxonomies */
        $taxonomies = json_decode($release->taxonomies, true, flags: JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $summary */
        $summary = json_decode($release->outline_summary, true, flags: JSON_THROW_ON_ERROR);

        $data = ['id' => $release->id, 'published_at' => Carbon::parse($release->published_at)->toISOString()]
            + Arr::only($course, ['slug', 'title', 'subtitle', 'short_description', 'locale', 'estimated_study_minutes'])
            + Arr::only($summary, ['lesson_count', 'duration_seconds', 'preview_available']);
        $cover = $course['cover_media_id'] ?? null;
        $data['cover_image_url'] = is_string($cover) ? route('media.image', ['id' => $cover], absolute: false) : null;
        $data['taxonomies'] = array_map(
            fn (array $taxonomy): array => Arr::only($taxonomy, ['id', 'type', 'name', 'slug']),
            $taxonomies,
        );

        if (isset($release->modules)) {
            /** @var list<array<string, mixed>> $modules */
            $modules = json_decode($release->modules, true, flags: JSON_THROW_ON_ERROR);
            $data += Arr::only($course, ['description', 'objectives', 'requirements', 'meta_title', 'meta_description']);
            $data['modules'] = array_map(
                fn (array $module): array => Arr::only($module, ['id', 'title', 'position']) + [
                    'lessons' => array_map(
                        fn (array $lesson): array => Arr::only($lesson, ['id', 'title', 'type', 'duration_seconds', 'position']) + [
                            'preview_available' => ($lesson['preview_enabled'] ?? false) === true,
                        ],
                        $module['lessons'],
                    ),
                ],
                $modules,
            );
        }

        return $data;
    }
}
