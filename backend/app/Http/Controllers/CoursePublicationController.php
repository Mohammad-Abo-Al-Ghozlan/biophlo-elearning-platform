<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\User;
use App\Services\CoursePublication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class CoursePublicationController
{
    public function transition(Request $request, CoursePublication $publication, string $id): JsonResponse
    {
        $actor = $request->user('web');
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'action' => ['sometimes', 'required', 'in:review,draft,schedule,publish,archive'],
            'publish_at' => ['required_if:action,schedule', 'prohibited_unless:action,schedule', 'date_format:Y-m-d\TH:i:sP'],
        ]);
        $at = isset($data['publish_at']) ? Carbon::parse($data['publish_at'])->utc() : null;

        return response()->json(['data' => $publication->transition($id, $actor, $data['action'] ?? 'publish', $at)]);
    }

    public function versions(Request $request, string $id): JsonResponse
    {
        Course::query()->findOrFail($id);
        $paging = $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000']]);
        $page = DB::table('biophlo.course_versions')->where('course_id', $id)->orderByDesc('version')
            ->paginate(perPage: 50, page: (int) ($paging['page'] ?? 1));
        $items = array_map(static function (object $item): array {
            return [
                'id' => $item->id, 'version' => $item->version, 'published_at' => $item->published_at,
                'published_by' => $item->published_by, 'snapshot' => json_decode($item->snapshot, true, flags: JSON_THROW_ON_ERROR),
            ];
        }, $page->items());

        return response()->json(['data' => $items, 'meta' => ['page' => $page->currentPage(), 'per_page' => 50, 'total' => $page->total()]]);
    }
}
