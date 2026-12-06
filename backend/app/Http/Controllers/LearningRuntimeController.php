<?php

namespace App\Http\Controllers;

use App\Http\PlatformResponses as Api;
use App\Services\AccessPolicy;
use App\Services\LearningAccess;
use App\Services\Runtime\PackageImports;
use App\Services\Runtime\RuntimeProgress;
use App\Services\Runtime\ScormArchive;
use App\Services\SecurityAudit;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

final class LearningRuntimeController
{
    public function __construct(
        private readonly RuntimeProgress $runtime,
        private readonly LearningAccess $learning,
        private readonly AccessPolicy $access,
    ) {}

    public function upload(Request $request, PackageImports $imports): JsonResponse
    {
        $values = Api::input($request, ['course_id' => 'required|uuid', 'file' => 'required|file|max:'.intdiv(ScormArchive::MAX_BYTES, 1024)]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        $package = $imports->queue(Api::actor($request), $values['course_id'], $file);

        return Api::data(['id' => $package->id, 'state' => $package->state, 'standard' => $package->standard], 202);
    }

    public function packages(Request $request): JsonResponse
    {
        $filters = $request->validate(['course_id' => 'sometimes|uuid', 'state' => 'sometimes|in:queued,importing,ready,failed']);
        $query = DB::table('biophlo.package_versions')->where($filters)->select(
            'id', 'course_id', 'standard', 'sha256', 'state', 'failure_code', 'failures', 'created_at',
        );

        return Api::page($query->orderByDesc('created_at')->orderByDesc('id'), $request);
    }

    public function select(Request $request, PackageImports $imports, string $id): JsonResponse
    {
        $values = Api::input($request, ['release_id' => 'required|uuid']);
        $imports->select(Api::actor($request), $id, strtolower($values['release_id']));

        return Api::data(['id' => $id, 'release_id' => $values['release_id']]);
    }

    public function retryImport(Request $request, SecurityAudit $audit, string $id): JsonResponse
    {
        DB::transaction(function () use ($request, $audit, $id): void {
            $changed = DB::table('biophlo.package_versions')->where('id', $id)->where('state', 'failed')
                ->where('failure_code', 'import_unavailable')->update(['state' => 'queued', 'run_after' => now()->utc(), 'failure_code' => null]);
            abort_unless($changed === 1, 409, 'Only unavailable imports can be retried.');
            $audit->write('runtime.import_retried', Api::actor($request)->id, $id);
        });

        return Api::data(['id' => $id, 'queued' => true], 202);
    }

    public function launch(Request $request): JsonResponse
    {
        abort_unless(Config::boolean('learning.runtime.enabled'), 503, 'The hosted player is not enabled.');
        $values = Api::input($request, ['course_id' => 'required|uuid', 'request_id' => 'required|uuid', 'restart' => 'sometimes|boolean:strict']);

        return Api::data($this->runtime->launch(Api::actor($request), strtolower($values['course_id']), $values['request_id'], $values['restart'] ?? false), 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function callback(Request $request): Response
    {
        $secret = Config::string('learning.runtime.postback_secret');
        abort_unless(Config::boolean('learning.runtime.enabled') && strlen($secret) >= 32
            && hash_equals(Config::string('learning.runtime.postback_user'), $request->getUser() ?? '')
            && hash_equals($secret, $request->getPassword() ?? ''), 401);
        abort_unless($request->isJson() && strlen($request->getContent()) <= 65536, 422);
        $values = $request->json()->all();
        $this->runtime->wake($values);

        return response()->noContent();
    }

    public function learnerReports(Request $request, string $type): JsonResponse
    {
        $id = Api::actor($request)->id;
        if ($type === 'dashboard') {
            $available = $this->learning->enrollmentQuery()->where('e.learner_id', $id)
                ->whereIn('e.id', $this->learning->currentGrants()->select('enrollment_id'))
                ->whereIn('e.course_id', DB::table('biophlo.courses')->where('status', 'published')->whereNotNull('current_version_id')->select('id'));
            $progress = $this->progressQuery()->where('e.learner_id', $id);
            $continue = (clone $progress)->whereIn('e.id', (clone $available)->select('e.id'))->whereNull('p.completed_at')
                ->orderByDesc('p.last_activity_at')->orderBy('e.id')->first();

            return Api::data([
                'accessible_courses' => $available->count(), 'completed_courses' => (clone $progress)->whereNotNull('p.completed_at')->count(),
                'continue_learning' => $continue,
            ]);
        }
        $query = $type === 'attempts' ? $this->attemptQuery() : $this->progressQuery();

        return Api::page($query->where('e.learner_id', $id)->orderByDesc($type === 'attempts' ? 'a.created_at' : 'p.last_activity_at')->orderBy($type === 'attempts' ? 'a.id' : 'e.id'), $request);
    }

    public function adminReports(Request $request, string $type): JsonResponse
    {
        $actor = Api::actor($request);
        $global = $this->access->allows($actor, 'view-reports');
        abort_unless($global || $this->access->allows($actor, 'view-assigned-reporting'), 403);
        $filters = $request->validate(['learner_id' => 'sometimes|uuid', 'course_id' => 'sometimes|uuid']);
        $query = $type === 'attempts' ? $this->attemptQuery() : $this->progressQuery();
        if (! $global) {
            $query->whereIn('e.course_id', $this->access->assignments($actor)->select('course_id'));
        }
        foreach ($filters as $field => $value) {
            $query->where('e.'.$field, $value);
        }

        return Api::page($query->orderByDesc($type === 'attempts' ? 'a.created_at' : 'p.last_activity_at')->orderBy($type === 'attempts' ? 'a.id' : 'e.id'), $request);
    }

    public function diagnostics(): JsonResponse
    {
        return Api::data([
            'enabled' => Config::boolean('learning.runtime.enabled'),
            'packages' => DB::table('biophlo.package_versions')->selectRaw('state, count(*)::integer as total')->groupBy('state')->pluck('total', 'state'),
            'failed_reconciliations' => $this->runtime->attempts()->where('sync_failures', '>=', 8)->count(),
        ]);
    }

    public function retryAttempt(Request $request, SecurityAudit $audit, string $id): JsonResponse
    {
        DB::transaction(function () use ($request, $audit, $id): void {
            $updated = $this->runtime->attempts()->where('id', $id)->whereNotNull('registered_at')
                ->update(['sync_failures' => 0, 'reconcile_after' => now()->utc()]);
            abort_unless($updated === 1, 404);
            $audit->write('runtime.reconcile_requested', Api::actor($request)->id, $id);
        });

        return Api::data(['id' => $id, 'queued' => true], 202);
    }

    private function attemptQuery(): Builder
    {
        return DB::table('biophlo.runtime_attempts as a')->join('biophlo.enrollments as e', 'e.id', '=', 'a.enrollment_id')
            ->select('a.id', 'e.course_id', 'e.learner_id', 'a.course_version_id', 'a.sequence', 'a.completion', 'a.success', 'a.percent', 'a.score', 'a.seconds', 'a.launched_at', 'a.created_at');
    }

    private function progressQuery(): Builder
    {
        return $this->learning->enrollmentQuery()->join('biophlo.learning_progress as p', 'p.enrollment_id', '=', 'e.id')
            ->join('biophlo.runtime_attempts as a', 'a.id', '=', 'p.last_attempt_id')
            ->join('biophlo.course_versions as v', 'v.id', '=', 'a.course_version_id')
            ->select('e.course_id', 'e.learner_id', 'p.last_attempt_id', 'p.best_percent', 'p.best_score', 'p.seconds', 'p.completed_at', 'p.last_activity_at')
            ->selectRaw("v.snapshot -> 'course' ->> 'title' AS title");
    }
}
