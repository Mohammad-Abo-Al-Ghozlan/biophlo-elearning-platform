<?php

namespace App\Http\Controllers;

use App\Http\PlatformResponses as Api;
use App\Models\User;
use App\Services\AccessPolicy;
use App\Services\AnalyticsEvents;
use App\Services\BulkOperations;
use App\Services\ExportJobs;
use App\Services\Reporting;
use App\Services\SecurityAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DataOperationsController
{
    public function __construct(
        private readonly AccessPolicy $access,
        private readonly Reporting $reports,
        private readonly ExportJobs $exports,
        private readonly BulkOperations $bulk,
        private readonly SecurityAudit $audit,
    ) {}

    public function recordEvent(Request $request, AnalyticsEvents $events): JsonResponse
    {
        Api::input($request, ['type' => 'required|in:acquisition', 'consent' => 'required|boolean:strict|accepted']);
        $events->acquisition(Api::actor($request)->id);

        return Api::data(['recorded' => true], 202);
    }

    public function report(Request $request, string $type): JsonResponse
    {
        $filters = $this->reports->filters($request->query(), $type);
        $response = Api::page($this->reports->query(Api::actor($request), $type, $filters), $request);
        $data = $response->getData(true);
        $data['meta'] += ['filters' => $filters, 'timezone' => 'UTC', 'columns' => $this->reports->columns($type)];

        return $response->setData($data);
    }

    public function exports(Request $request, ?string $id = null): JsonResponse
    {
        $actor = Api::actor($request);
        abort_unless($this->exports->authorized($actor), 403);
        if ($request->isMethod('POST')) {
            $data = Api::input($request, [
                'report_type' => 'required|in:'.implode(',', Reporting::TYPES), 'request_id' => 'required|uuid',
                'filters' => 'sometimes|required|array:from,to,course_id,cohort_id',
            ]);
            $filters = $this->reports->filters($data['filters'] ?? [], $data['report_type']);
            $job = $this->exports->request($actor, $data['report_type'], $filters, $data['request_id']);

            return Api::data($this->exportRecord($job), 202);
        }
        $query = $this->exports->query()->where('requested_by', $actor->id);
        if ($id === null) {
            $filters = $request->validate(['state' => 'sometimes|in:queued,processing,ready,expired,failed', 'report_type' => 'sometimes|in:'.implode(',', Reporting::TYPES)]);

            return Api::page($query->where($filters)->orderByDesc('created_at')->orderByDesc('id'), $request, $this->exportRecord(...));
        }

        return Api::data($this->exportRecord($query->where('id', $id)->firstOrFail()));
    }

    public function download(Request $request, string $id): StreamedResponse
    {
        $actor = Api::actor($request);
        abort_unless($this->exports->authorized($actor), 403);
        $this->exports->query()->where(['id' => $id, 'requested_by' => $actor->id, 'state' => 'ready'])
            ->where('expires_at', '>', now()->utc())->firstOrFail(['id']);
        $this->audit->write('report.export_downloaded', $actor->id, $id);

        return Storage::disk('biophlo-private')->download(ExportJobs::objectKey($id), 'biophlo-report.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $actor = Api::actor($request);
        abort_unless($this->access->allows($actor, 'manage-enrollments'), 403);
        $data = Api::input($request, [
            'rows' => 'required|array|list|min:1|max:100', 'dry_run' => 'required|boolean:strict', 'request_id' => 'required_if:dry_run,false|uuid',
        ]);
        $rows = $this->bulk->validateImport($data['rows']);
        if ($data['dry_run']) {
            return Api::data(['dry_run' => true, 'rows' => $rows]);
        }
        abort_unless(isset($data['request_id']), 422);
        // Do not persist malformed row contents (potentially arbitrary personal data).
        $safe = array_map(static function (mixed $row): array {
            if (! is_array($row) || array_diff(array_keys($row), ['course_id', 'learner_id']) !== []
                || ! Str::isUuid($row['course_id'] ?? null) || ! Str::isUuid($row['learner_id'] ?? null)) {
                return [];
            }

            return ['course_id' => strtolower($row['course_id']), 'learner_id' => strtolower($row['learner_id'])];
        }, $data['rows']);

        return Api::data($this->bulkRecord($this->bulk->queue($actor, 'enrollments', $data['request_id'], ['rows' => $safe])), 202);
    }

    public function importHistory(Request $request, ?string $id = null): JsonResponse
    {
        $query = $this->bulk->jobs()->where(['requested_by' => Api::actor($request)->id, 'kind' => 'enrollments']);
        if ($id !== null) {
            return Api::data($this->bulkRecord($query->where('id', $id)->firstOrFail()));
        }

        return Api::page($query->orderByDesc('created_at')->orderByDesc('id'), $request, $this->bulkRecord(...));
    }

    public function retention(Request $request): JsonResponse
    {
        $actor = $this->owner($request);
        if ($request->isMethod('PATCH')) {
            $data = Api::input($request, ['days' => 'present|nullable|integer|between:30,3650']);
            DB::transaction(function () use ($data, $actor): void {
                DB::table('biophlo.retention_policies')->where('scope', 'closed_inquiries')
                    ->update(['days' => $data['days'], 'approved_by' => $data['days'] === null ? null : $actor->id]);
                $this->audit->write('data.retention_policy', $actor->id, null, ['scope' => 'closed_inquiries', 'days' => $data['days']]);
            });
        }

        return Api::data(['scope' => 'closed_inquiries', 'days' => $this->bulk->retentionDays()]);
    }

    public function hold(Request $request, string $id): JsonResponse
    {
        $actor = $this->owner($request);
        $values = Api::input($request, ['enabled' => 'required|boolean:strict', 'reason' => 'required|in:legal_hold,investigation,hold_released']);
        DB::transaction(function () use ($actor, $id, $values): void {
            $row = DB::table('biophlo.inquiries')->where('id', $id);
            $row->lockForUpdate()->firstOrFail(['id']);
            $row->update(['legal_hold' => $values['enabled']]);
            $this->audit->write('data.inquiry_hold', $actor->id, $id, ['enabled' => $values['enabled'], 'reason' => $values['reason']]);
        });

        return Api::data(['id' => $id, 'legal_hold' => $values['enabled']]);
    }

    public function purgeInquiries(Request $request, ?string $id = null): JsonResponse
    {
        $actor = $this->owner($request);
        if ($request->isMethod('GET')) {
            return Api::data($this->bulkRecord($this->bulk->jobs()->where(['id' => $id, 'requested_by' => $actor->id, 'kind' => 'retention'])->firstOrFail()));
        }
        $days = $this->bulk->retentionDays();
        abort_if($days === null, 409, 'An approved retention policy is required.');
        $data = Api::input($request, ['dry_run' => 'required|boolean:strict', 'cutoff' => 'required|date_format:Y-m-d', 'request_id' => 'required_if:dry_run,false|uuid']);
        $cutoff = Carbon::parse($data['cutoff'], 'UTC')->startOfDay();
        abort_if($cutoff->gt(now()->utc()->subDays($days)), 422, 'The date must be within the approved retention policy.');
        if ($data['dry_run']) {
            $count = DB::table('biophlo.inquiries')->where('status', 'closed')->where('legal_hold', false)->where('closed_at', '<=', $cutoff)->count();

            return Api::data(['dry_run' => true, 'eligible' => $count, 'batch_limit' => 200]);
        }
        abort_unless(isset($data['request_id']), 422);

        return Api::data($this->bulkRecord($this->bulk->queue($actor, 'retention', $data['request_id'], ['days' => $days, 'cutoff' => $cutoff->toISOString()])), 202);
    }

    private function owner(Request $request): User
    {
        $actor = Api::actor($request);
        abort_unless($this->access->hasRole($actor, 'owner'), 403);

        return $actor;
    }

    /** @return array<string, mixed> */
    private function exportRecord(stdClass $job): array
    {
        $active = $job->state === 'ready' && $job->expires_at !== null && Carbon::parse($job->expires_at)->isFuture();

        return [
            'id' => $job->id, 'report_type' => $job->report_type, 'filters' => json_decode($job->filters, true, flags: JSON_THROW_ON_ERROR),
            'state' => $job->state === 'ready' && ! $active ? 'expired' : $job->state,
            'row_count' => $job->row_count, 'failure_code' => $job->failure_code, 'created_at' => $job->created_at, 'expires_at' => $job->expires_at,
            'download_url' => $active ? URL::temporarySignedRoute('reports.export.download', now()->addMinutes(5), ['id' => $job->id], absolute: false) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function bulkRecord(stdClass $job): array
    {
        return [
            'id' => $job->id, 'kind' => $job->kind, 'state' => $job->state, 'created_at' => $job->created_at,
            'result' => $job->result === null ? null : json_decode($job->result, true, flags: JSON_THROW_ON_ERROR),
        ];
    }
}
