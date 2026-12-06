<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Throwable;

final class ExportJobs
{
    private const ROW_LIMIT = 10000;

    public function __construct(private readonly Reporting $reports, private readonly AccessPolicy $access, private readonly SecurityAudit $audit) {}

    public function query(): Builder
    {
        return DB::table('biophlo.export_jobs');
    }

    public function authorized(User $actor): bool
    {
        return $this->access->allows($actor, 'manage-exports') && $this->access->allows($actor, 'view-reports');
    }

    /** @param array{from: string, to: string, course_id?: string, cohort_id?: string} $filters */
    public function request(User $actor, string $type, array $filters, string $requestId): stdClass
    {
        abort_unless($this->authorized($actor), 403);

        return DB::transaction(function () use ($actor, $type, $filters, $requestId): stdClass {
            $key = ['requested_by' => $actor->id, 'request_id' => $requestId];
            $id = (string) Str::uuid7();
            $added = $this->query()->insertOrIgnore($key + ['id' => $id, 'report_type' => $type, 'filters' => json_encode($filters, JSON_THROW_ON_ERROR)]);
            $job = $this->query()->where($key)->firstOrFail();
            abort_unless($job->report_type === $type && json_decode($job->filters, true, flags: JSON_THROW_ON_ERROR) == $filters, 409);
            if ($added === 1) {
                $this->audit->write('report.export_requested', $actor->id, $id, ['type' => $type]);
            }

            return $job;
        });
    }

    public function processOne(): bool
    {
        $job = DB::transaction(function (): ?stdClass {
            $record = $this->query()->whereIn('state', ['queued', 'processing'])->whereRaw('run_after <= statement_timestamp()')
                ->orderBy('run_after')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($record !== null) {
                $this->query()->where('id', $record->id)->update(['state' => 'processing', 'run_after' => now()->addMinutes(5)->utc()]);
            }

            return $record;
        });
        if ($job === null) {
            return false;
        }
        $row = $this->query()->where('id', $job->id);
        $actor = User::query()->find($job->requested_by);
        if ($actor === null || ! $this->authorized($actor)) {
            $row->update(['state' => 'failed', 'failure_code' => 'permission_revoked']);

            return true;
        }
        $file = tmpfile();
        try {
            if (! is_resource($file)) {
                throw new RuntimeException('Export temporary storage unavailable.');
            }
            $columns = $this->reports->columns($job->report_type);
            $data = $this->reports->query($actor, $job->report_type, json_decode($job->filters, true, flags: JSON_THROW_ON_ERROR))
                ->limit(self::ROW_LIMIT + 1)->get();
            if ($data->count() > self::ROW_LIMIT) {
                $row->update(['state' => 'failed', 'failure_code' => 'row_limit']);

                return true;
            }
            fputcsv($file, array_values($columns), ',', '"', '');
            foreach ($data as $result) {
                $cells = [];
                foreach (array_keys($columns) as $name) {
                    $cells[] = self::csvCell((string) ($result->{$name} ?? ''));
                }
                if (fputcsv($file, $cells, ',', '"', '') === false) {
                    throw new RuntimeException('Export could not be written.');
                }
            }
            rewind($file);
            if (! Storage::disk('biophlo-private')->put(self::objectKey($job->id), $file)) {
                throw new RuntimeException('Export object unavailable.');
            }
            DB::transaction(function () use ($job, $row, $data): void {
                $row->update(['state' => 'ready', 'row_count' => $data->count(), 'expires_at' => now()->addDay()->utc()]);
                $this->audit->write('report.export_ready', $job->requested_by, $job->id, ['rows' => $data->count()]);
            });
        } catch (Throwable $error) {
            // Hide and retry cleanup of any partial object. A new explicit request can retry the report.
            $row->update(['state' => 'failed', 'failure_code' => 'export_unavailable', 'expires_at' => now()->utc()]);
            report($error);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }

        return true;
    }

    public function cleanup(): void
    {
        $ids = $this->query()->whereIn('state', ['ready', 'failed'])->where('expires_at', '<=', now()->utc())->orderBy('expires_at')->limit(30)->pluck('id');
        foreach ($ids as $id) {
            if (Storage::disk('biophlo-private')->delete(self::objectKey($id))) {
                $this->query()->where('id', $id)->where('expires_at', '<=', now()->utc())->update(['state' => 'expired']);
            }
        }
    }

    public static function objectKey(string $id): string
    {
        return 'exports/'.$id.'.csv';
    }

    public static function csvCell(string $value): string
    {
        return preg_match('/\A(?:[\x00-\x20\x7f\p{Z}\x{FEFF}]*[=+\-@＝＋－＠]|[\t\r\n])/u', $value) === 1 ? "'".$value : $value;
    }
}
