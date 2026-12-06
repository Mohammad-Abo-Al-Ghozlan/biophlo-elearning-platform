<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class BulkOperations
{
    public function __construct(private readonly AccessPolicy $access, private readonly LearningAccess $learning, private readonly SecurityAudit $audit) {}

    public function jobs(): Builder
    {
        return DB::table('biophlo.bulk_jobs');
    }

    /**
     * @param  list<mixed>  $rows
     * @return list<array{row: int, state: string, code: string|null}>
     */
    public function validateImport(array $rows): array
    {
        $seen = [];
        $results = [];
        foreach ($rows as $index => $row) {
            $shape = is_array($row) && ! array_diff(array_keys($row), ['learner_id', 'course_id']);
            $errors = ! $shape || Validator::make($row, ['learner_id' => 'required|uuid', 'course_id' => 'required|uuid'])->fails();
            $code = 'invalid_row';
            if (! $errors) {
                $key = strtolower($row['learner_id'].'|'.$row['course_id']);
                $code = isset($seen[$key]) ? 'duplicate_row' : null;
                $seen[$key] = true;
                if ($code === null && (! $this->access->eligible(strtolower($row['learner_id']), 'learner')
                    || ! DB::table('biophlo.courses')->where('id', $row['course_id'])->where('status', 'published')->whereNotNull('current_version_id')->exists())) {
                    $code = 'not_eligible';
                }
            }
            $results[] = ['row' => $index + 1, 'state' => $code === null ? 'ready' : 'rejected', 'code' => $code];
        }

        return $results;
    }

    /** @param array<string, mixed> $input */
    public function queue(User $actor, string $kind, string $requestId, array $input): stdClass
    {
        return DB::transaction(function () use ($actor, $kind, $requestId, $input): stdClass {
            $id = (string) Str::uuid7();
            $key = ['requested_by' => $actor->id, 'request_id' => $requestId];
            $digest = hash('sha256', json_encode([$kind, $input], JSON_THROW_ON_ERROR));
            $added = $this->jobs()->insertOrIgnore($key + [
                'id' => $id, 'kind' => $kind, 'input_digest' => $digest, 'input' => json_encode($input, JSON_THROW_ON_ERROR),
            ]);
            $job = $this->jobs()->where($key)->firstOrFail();
            abort_unless(hash_equals($job->input_digest, $digest), 409);
            if ($added === 1) {
                $this->audit->write('data.job_queued', $actor->id, $id, ['kind' => $kind]);
            }

            return $job;
        });
    }

    public function retentionDays(): ?int
    {
        $days = DB::table('biophlo.retention_policies')->where('scope', 'closed_inquiries')->whereNotNull('approved_by')->value('days');

        return is_int($days) ? $days : null;
    }

    public function processOne(): bool
    {
        return DB::transaction(function (): bool {
            $job = $this->jobs()->where('state', 'queued')->whereRaw('run_after <= statement_timestamp()')
                ->orderBy('run_after')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($job === null) {
                return false;
            }
            $user = User::query()->find($job->requested_by);
            $kind = $job->kind;
            $payload = json_decode($job->input, true, flags: JSON_THROW_ON_ERROR);
            $permitted = $user instanceof User && $this->access->allows($user, 'manage-data-operations')
                && ($kind === 'enrollments' ? $this->access->allows($user, 'manage-enrollments') : $this->access->hasRole($user, 'owner'));
            $state = 'finished';
            if (! $permitted) {
                $result = ['code' => 'permission_revoked'];
                $state = 'failed';
            } elseif ($kind === 'enrollments') {
                $result = ['rows' => $this->applyImport($user, $job, $payload['rows'])];
            } else {
                $days = $this->retentionDays();
                if ($days === null || $days !== ($payload['days'] ?? null)) {
                    $result = ['code' => 'retention_policy_changed'];
                    $state = 'failed';
                } else {
                    $deleted = DB::select('SELECT biophlo.purge_closed_inquiries(?, ?) AS id', [$user->id, $payload['cutoff']]);
                    foreach ($deleted as $record) {
                        $this->audit->write('data.inquiry_purged', $user->id, $record->id, ['job_id' => $job->id]);
                    }
                    $result = ['deleted_count' => count($deleted), 'batch_limit' => 200];
                }
            }
            $this->jobs()->where('id', $job->id)->update(['state' => $state, 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'input' => '{}']);
            $this->audit->write('data.job_finished', $user?->id, $job->id, ['kind' => $kind, 'state' => $state]);

            return true;
        }, 3);
    }

    /**
     * @param  list<mixed>  $rows
     * @return list<array{row: int, state: string, code: string|null}>
     */
    private function applyImport(User $actor, stdClass $job, array $rows): array
    {
        $results = $this->validateImport($rows);
        foreach ($results as $index => &$result) {
            if ($result['state'] !== 'ready') {
                continue;
            }
            $row = $rows[$index];
            // Stable per-job/row request ID, with a UUIDv4 layout for PostgreSQL.
            $hash = hash('sha256', $job->id.':'.$index);
            $requestId = substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3).'-a'.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
            try {
                $this->learning->grant($actor, strtolower($row['learner_id']), strtolower($row['course_id']), $requestId, now(), null, 'school_enrollment');
                $result['state'] = 'applied';
            } catch (HttpExceptionInterface $error) {
                $result['state'] = 'rejected';
                $result['code'] = $error->getStatusCode() === 403 ? 'requirements_unmet' : 'grant_unavailable';
            } catch (Throwable $error) {
                $result['state'] = 'rejected';
                $result['code'] = 'processing_error';
                report($error);
            }
        }
        unset($result);

        return $results;
    }
}
