<?php

namespace App\Http\Controllers;

use App\Http\Resources\CatalogCourseResource;
use App\Http\Resources\PaginatedResource;
use App\Models\Course;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class CourseCatalogController
{
    public function index(Request $request): JsonResponse
    {
        $rules = [
            'q' => ['nullable', 'string', 'max:120', 'regex:/\A[^\x00]*\z/u'],
            'sort' => ['sometimes', 'required', 'in:newest,title'],
            ...PaginatedResource::rules(),
        ];
        foreach (array_keys(Course::TAXONOMY_TYPES) as $field) {
            $rules[$field] = ['sometimes', 'required', 'uuid'];
        }
        $filters = Validator::make($request->query(), $rules)->validate();

        $query = $this->published()->where('versions.snapshot->course->visibility', 'public');
        foreach (Course::TAXONOMY_TYPES as $field => $type) {
            if (isset($filters[$field])) {
                $query->whereJsonContains('versions.snapshot->taxonomies', [
                    ['type' => $type->value, 'id' => strtolower($filters[$field])],
                ]);
            }
        }
        if (isset($filters['q'])) {
            $query->whereRaw(<<<'SQL'
                strpos(lower(concat_ws(' ',
                    versions.snapshot -> 'course' ->> 'title',
                    versions.snapshot -> 'course' ->> 'subtitle',
                    versions.snapshot -> 'course' ->> 'short_description'
                )), lower(?)) > 0
                SQL, [$filters['q']]);
        }

        if (($filters['sort'] ?? 'newest') === 'title') {
            $query->orderByRaw("lower(versions.snapshot -> 'course' ->> 'title') ASC");
        } else {
            $query->orderByDesc('versions.published_at');
        }

        return PaginatedResource::fromQuery($query->orderBy('courses.id'), $filters, CatalogCourseResource::class);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $release = $this->published()
            ->whereIn('versions.snapshot->course->visibility', ['public', 'unlisted'])
            ->where('courses.slug', $slug)
            ->selectRaw("versions.snapshot -> 'modules' AS modules, versions.snapshot -> 'course' ->> 'visibility' AS visibility")
            ->first();
        abort_if($release === null, 404);

        $response = (new CatalogCourseResource($release))->response($request);
        if ($release->visibility === 'unlisted') {
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        return $response;
    }

    private function published(): Builder
    {
        return DB::table('biophlo.courses as courses')
            ->join('biophlo.course_versions as versions', 'versions.id', '=', 'courses.current_version_id')
            ->where('courses.status', 'published')
            ->select('courses.id', 'versions.published_at')
            ->selectRaw("versions.snapshot -> 'course' AS course, versions.snapshot -> 'taxonomies' AS taxonomies")
            ->selectRaw(<<<'SQL'
                (SELECT json_build_object(
                    'lesson_count', count(*),
                    'duration_seconds', sum((value ->> 'duration_seconds')::bigint),
                    'preview_available', coalesce(bool_or((value ->> 'preview_enabled')::boolean), false)
                ) FROM jsonb_path_query(versions.snapshot, '$.modules[*].lessons[*]') AS lesson(value)) AS outline_summary
                SQL);
    }
}
