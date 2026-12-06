<?php

namespace App\Http\Controllers;

use App\Http\PlatformResponses as Api;
use App\Services\LearningAccess;
use App\Services\MediaVault;
use App\Services\SecurityAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class LearningAccessController
{
    public function __construct(private readonly LearningAccess $access) {}

    public function adminIndex(Request $request): JsonResponse
    {
        $filters = $request->validate(['course_id' => 'sometimes|uuid', 'learner_id' => 'sometimes|uuid']);
        $query = $this->access->enrollmentQuery()->join('biophlo.access_grants as g', 'g.enrollment_id', '=', 'e.id')
            ->select('g.id', 'e.course_id', 'e.learner_id', 'g.starts_at', 'g.ends_at', 'g.revoked_at', 'g.source', 'g.reason', 'g.created_at');
        foreach ($filters as $key => $value) {
            $query->where('e.'.$key, $value);
        }

        return Api::page($query->orderByDesc('g.created_at')->orderByDesc('g.id'), $request);
    }

    public function grant(Request $request): JsonResponse
    {
        $data = Api::input($request, [
            'learner_id' => 'required|uuid', 'course_id' => 'required|uuid', 'request_id' => 'required|uuid',
            'starts_at' => 'sometimes|required|date_format:Y-m-d\TH:i:sP', 'ends_at' => 'sometimes|nullable|date_format:Y-m-d\TH:i:sP',
            'reason' => 'required|in:school_enrollment,support,scholarship,staff_approval',
        ]);
        $record = $this->access->grant(Api::actor($request), strtolower($data['learner_id']), strtolower($data['course_id']), $data['request_id'],
            isset($data['starts_at']) ? Carbon::parse($data['starts_at']) : now(),
            isset($data['ends_at']) ? Carbon::parse($data['ends_at']) : null, $data['reason']);

        return Api::data($record, 201);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['reason' => 'required|in:school_request,account_support,policy_violation,correction']);
        $this->access->revoke(Api::actor($request), $id, $data['reason']);

        return Api::data(['id' => $id, 'revoked' => true]);
    }

    public function courses(Request $request, ?string $id = null): JsonResponse
    {
        $learner = Api::actor($request);
        $query = $this->access->enrollmentQuery()->where('e.learner_id', $learner->id)
            ->join('biophlo.courses as c', 'c.id', '=', 'e.course_id')
            ->leftJoin('biophlo.course_versions as v', 'v.id', '=', 'c.current_version_id')
            ->select('e.course_id', 'e.created_at as enrolled_at')
            ->selectRaw("v.snapshot -> 'course' ->> 'title' AS title")
            ->selectRaw("(c.status = 'published' AND c.current_version_id IS NOT NULL AND EXISTS (".
                $this->access->currentGrants()->whereColumn('enrollment_id', 'e.id')->selectRaw('1')->toSql().')) AS access_active',
                $this->access->currentGrants()->getBindings())
            ->orderByDesc('e.created_at')->orderBy('e.id');
        if ($id === null) {
            return Api::page($query, $request);
        }

        return Api::data($query->where('e.course_id', $id)->firstOrFail());
    }

    public function modules(Request $request, string $id): JsonResponse
    {
        $learner = Api::actor($request);
        abort_unless($this->access->canStudy($learner, $id), 404);
        $release = $this->access->release($id);
        $this->access->assertRequirements($learner, $release);

        return Api::data(['release_id' => $release->id, 'modules' => $this->access->snapshot($release)['modules'] ?? []]);
    }

    public function configurePreview(Request $request, string $id, MediaVault $vault, SecurityAudit $audit): JsonResponse
    {
        $data = Api::input($request, ['media_id' => 'present|nullable|uuid']);
        $actor = Api::actor($request);
        $release = $this->access->release($id);
        DB::transaction(function () use ($data, $release, $actor, $vault, $audit, $id): void {
            $table = DB::table('biophlo.course_previews');
            if ($data['media_id'] === null) {
                $table->where('course_version_id', $release->id)->delete();
            } else {
                $file = $vault->pdf($data['media_id'], lock: true);
                abort_unless($file !== null && $vault->canRead($actor, $file), 422, 'Select an approved preview PDF.');
                $table->upsert([
                    'course_version_id' => $release->id, 'media_id' => $file->id, 'configured_by' => $actor->id,
                ], ['course_version_id'], ['media_id', 'configured_by']);
            }
            $audit->write('learning.preview_configured', $actor->id, $id);
        });

        return Api::data(['release_id' => $release->id, 'available' => $data['media_id'] !== null]);
    }

    public function preview(string $slug, MediaVault $vault): JsonResponse
    {
        $version = $this->publicPreview($slug);
        abort_unless($vault->pdf($version->media_id) !== null, 404);

        return Api::data(['url' => URL::temporarySignedRoute('learning.preview.file', now()->addMinutes(5), [
            'slug' => $slug, 'release' => $version->id, 'asset' => $version->media_id,
        ], absolute: false)]);
    }

    public function previewFile(string $slug, string $release, string $asset, MediaVault $vault): StreamedResponse
    {
        $version = $this->publicPreview($slug);
        abort_unless($version->id === $release && $version->media_id === $asset, 404);
        $file = $vault->pdf($asset);
        abort_if($file === null, 404);

        return $vault->downloadFile($file);
    }

    private function publicPreview(string $slug): \stdClass
    {
        return DB::table('biophlo.courses as c')->where('c.slug', $slug)->where('c.status', 'published')
            ->join('biophlo.course_versions as v', 'v.id', '=', 'c.current_version_id')
            ->join('biophlo.course_previews as p', 'p.course_version_id', '=', 'v.id')
            ->whereIn('v.snapshot->course->visibility', ['public', 'unlisted'])
            ->whereRaw("jsonb_path_exists(v.snapshot, '$.modules[*].lessons[*] ? (@.preview_enabled == true)')")
            ->firstOrFail(['v.id', 'p.media_id']);
    }
}
