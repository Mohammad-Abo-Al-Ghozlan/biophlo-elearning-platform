<?php

namespace App\Services\Runtime;

use App\Contracts\LearningRuntime;
use App\Models\User;
use App\Services\Achievements;
use App\Services\AnalyticsEvents;
use App\Services\CoursePrerequisiteGraph;
use App\Services\LearningAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Throwable;

final class RuntimeProgress
{
    public function __construct(
        private readonly LearningRuntime $runtime,
        private readonly LearningAccess $access,
        private readonly CoursePrerequisiteGraph $graph,
        private readonly Achievements $badges,
        private readonly AnalyticsEvents $analytics,
    ) {}

    public function attempts(): Builder
    {
        return DB::table('biophlo.runtime_attempts');
    }

    /** @return array{attempt_id: string, url: string, origin: string} */
    public function launch(User $actor, string $courseId, string $requestId, bool $restart): array
    {
        $attempt = $this->graph->readLocked(function () use ($actor, $courseId, $requestId, $restart): stdClass {
            DB::table('biophlo.courses')->where('id', $courseId)->sharedLock()->firstOrFail(['id']);
            abort_unless($this->access->canStudy($actor, $courseId), 403);
            $enrollment = $this->access->enrollmentQuery()->where(['e.learner_id' => $actor->id, 'e.course_id' => $courseId])->firstOrFail();
            $this->lockEnrollment($enrollment->id);
            $query = $this->attempts()->where('enrollment_id', $enrollment->id);
            $same = (clone $query)->where('request_id', $requestId)->first();
            $latest = (clone $query)->orderByDesc('sequence')->first();
            $resume = $same ?? (! $restart ? $latest : null);
            if ($resume !== null) {
                $this->access->assertRequirements($actor, $this->access->release($courseId, $resume->course_version_id));

                return $resume;
            }
            abort_if($latest !== null && $latest->launched_at === null, 409, 'Resume the pending attempt first.');
            if ($latest !== null && $restart) {
                abort_unless($latest->completion === 'completed' || $latest->success === 'failed', 409, 'Finish the active attempt before retrying.');
            }
            $release = $this->access->release($courseId);
            $this->access->assertRequirements($actor, $release);
            $package = DB::table('biophlo.course_runtime_links as link')->join('biophlo.package_versions as p', 'p.id', '=', 'link.package_id')
                ->where('link.course_version_id', $release->id)->where('p.state', 'ready')->first(['p.id']);
            abort_if($package === null, 409, 'No approved learning package is available for this release.');
            $id = (string) Str::uuid7();
            $this->attempts()->insert([
                'id' => $id, 'enrollment_id' => $enrollment->id, 'course_id' => $courseId, 'course_version_id' => $release->id,
                'package_id' => $package->id, 'request_id' => $requestId, 'sequence' => (int) ($latest->sequence ?? 0) + 1,
            ]);

            return $this->attempts()->where('id', $id)->firstOrFail();
        });
        $version = DB::table('biophlo.package_versions')->where('id', $attempt->package_id)->where('state', 'ready')->value('provider_version');
        abort_unless(is_int($version), 409);
        try {
            if ($attempt->registered_at === null) {
                $this->runtime->register($attempt->id, PackageImports::courseKey($attempt->package_id), $version, $this->pseudonym($actor->id));
                $this->attempts()->where('id', $attempt->id)->whereNull('registered_at')->update(['registered_at' => now()->utc()]);
            }
            $url = $this->runtime->launch($attempt->id);
        } catch (Throwable $error) {
            report($error);
            abort(503, 'The learning player is temporarily unavailable. Retry to resume the same attempt.');
        }
        abort_unless(ScormCloud::safeLaunch($url), 503);
        // Recheck after the network wait; a revoked grant must never receive a newly issued link.
        abort_unless($this->access->canStudy(User::query()->findOrFail($actor->id), $courseId), 403);
        $this->access->release($courseId, $attempt->course_version_id);
        $this->attempts()->where('id', $attempt->id)->update(['launched_at' => now()->utc(), 'reconcile_after' => now()->addMinutes(2)->utc(), 'sync_failures' => 0]);

        return ['attempt_id' => $attempt->id, 'url' => $url, 'origin' => ScormCloud::ORIGIN];
    }

    /** @param array<string, mixed> $payload */
    public function wake(array $payload): void
    {
        $id = $payload['id'] ?? null;
        if (! is_string($id) || ! Str::isUuid($id)) {
            return;
        }
        $course = data_get($payload, 'course.id');
        $version = data_get($payload, 'course.version');
        $updated = $payload['updated'] ?? null;
        if (! is_string($course) || ! is_int($version) || ! is_string($updated) || strlen($updated) > 55) {
            return;
        }
        DB::transaction(function () use ($id, $course, $version, $updated): void {
            $row = $this->attempts()->join('biophlo.package_versions as p', 'p.id', '=', 'runtime_attempts.package_id')
                ->where('runtime_attempts.id', $id)->whereNotNull('registered_at')->lock('FOR UPDATE OF runtime_attempts')
                ->first(['runtime_attempts.package_id', 'p.provider_version']);
            if ($row === null || $version !== $row->provider_version || $course !== PackageImports::courseKey($row->package_id)) {
                return;
            }
            $new = DB::table('biophlo.runtime_events')->insertOrIgnore([
                'fingerprint' => hash('sha256', $id.'|'.$updated), 'attempt_id' => $id,
            ]);
            if ($new === 1) {
                $this->attempts()->where('id', $id)->update(['reconcile_after' => now()->utc(), 'sync_failures' => 0]);
            }
        });
    }

    public function reconcileOne(): bool
    {
        $id = DB::transaction(function (): ?string {
            $row = $this->attempts()->whereNotNull('registered_at')->whereRaw('reconcile_after <= statement_timestamp()')
                ->orderBy('reconcile_after')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first(['id']);
            if ($row !== null) {
                $this->attempts()->where('id', $row->id)->update(['reconcile_after' => now()->addMinutes(5)->utc()]);
            }

            return $row->id ?? null;
        });
        if ($id === null) {
            return false;
        }
        try {
            $this->acceptSnapshot($id, $this->runtime->progress($id));
        } catch (Throwable $error) {
            $old = (int) $this->attempts()->where('id', $id)->value('sync_failures') + 1;
            $this->attempts()->where('id', $id)->update([
                'sync_failures' => $old, 'reconcile_after' => $old >= 8 ? null : now()->addSeconds(min(3600, 30 * 2 ** $old))->utc(),
            ]);
            report($error);
        }

        return true;
    }

    /** @param array<string, mixed> $payload A result fetched directly with application credentials, never the callback body. */
    public function acceptSnapshot(string $id, array $payload): void
    {
        DB::transaction(function () use ($id, $payload): void {
            $attempt = $this->attempts()->where('id', $id)->firstOrFail();
            $enrollment = $this->access->enrollmentQuery()->where('e.id', $attempt->enrollment_id)->firstOrFail();
            $this->lockEnrollment($enrollment->id);
            $attempt = $this->attempts()->where('id', $id)->lockForUpdate()->firstOrFail();
            $version = DB::table('biophlo.package_versions')->where('id', $attempt->package_id)->value('provider_version');
            $date = $payload['updated'] ?? null;
            if ($attempt->registered_at === null || ($payload['id'] ?? null) !== $id
                || data_get($payload, 'course.id') !== PackageImports::courseKey($attempt->package_id) || data_get($payload, 'course.version') !== $version
                || data_get($payload, 'learner.id') !== $this->pseudonym($enrollment->learner_id)
                || ! is_string($date) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T[0-9:.]+(?:Z|[+-]\d{2}:\d{2})\z/', $date)) {
                throw new RuntimeException('Runtime progress does not match a registered attempt.');
            }
            $updatedAt = Carbon::parse($date)->utc();
            if ($updatedAt->greaterThan(now()->addMinutes(5))) {
                throw new RuntimeException('Runtime progress date invalid.');
            }
            $due = $attempt->launched_at !== null && Carbon::parse($attempt->launched_at)->gt(now()->subDays(2))
                && $attempt->completion !== 'completed' ? now()->addMinutes(30)->utc() : null;
            if ($attempt->provider_updated_at !== null && $updatedAt->lessThanOrEqualTo(Carbon::parse($attempt->provider_updated_at))) {
                $this->attempts()->where('id', $id)->update(['reconcile_after' => $due, 'sync_failures' => 0]);

                return;
            }
            $completion = match ($payload['registrationCompletion'] ?? null) {
                'COMPLETED' => 'completed',
                'INCOMPLETE' => 'incomplete',
                default => null,
            };
            if ($attempt->completion === 'completed') {
                $completion = 'completed';
            }
            $success = match ($payload['registrationSuccess'] ?? null) {
                'PASSED' => 'passed',
                'FAILED' => 'failed',
                default => null,
            };
            $fraction = $this->number($payload['registrationCompletionAmount'] ?? null, 1);
            $percent = $fraction === null ? null : round(100 * $fraction, 2);
            $score = $this->number(data_get($payload, 'score.scaled'), 100);
            $seconds = $this->number($payload['totalSecondsTracked'] ?? null, 2147483647);
            $this->attempts()->where('id', $id)->update([
                'provider_updated_at' => $updatedAt->toISOString(), 'completion' => $completion ?? $attempt->completion,
                'success' => $success ?? $attempt->success, 'percent' => $percent ?? $attempt->percent,
                'score' => $score ?? $attempt->score, 'seconds' => $seconds === null ? $attempt->seconds : (int) max($seconds, $attempt->seconds ?? 0),
                'reconcile_after' => $completion === 'completed' ? null : $due, 'sync_failures' => 0,
            ]);
            $rollup = $this->attempts()->where('enrollment_id', $enrollment->id)->selectRaw(
                "max(CASE WHEN completion = 'completed' THEN 100 ELSE percent END) AS best_percent, max(score) AS best_score, sum(seconds) AS seconds, min(provider_updated_at) FILTER (WHERE completion = 'completed') AS completed_at, max(provider_updated_at) AS last_activity_at",
            )->firstOrFail();
            $key = ['enrollment_id' => $enrollment->id];
            $previous = DB::table('biophlo.learning_progress')->where($key)->first();
            $lastAttemptId = $this->attempts()->where($key)->whereNotNull('launched_at')->orderByDesc('sequence')->value('id') ?? $id;
            $aggregate = [
                'last_attempt_id' => $lastAttemptId, 'best_percent' => $rollup->best_percent, 'best_score' => $rollup->best_score,
                'seconds' => $rollup->seconds, 'completed_at' => $previous->completed_at ?? $rollup->completed_at, 'last_activity_at' => $rollup->last_activity_at,
            ];
            DB::table('biophlo.learning_progress')->upsert($key + $aggregate, ['enrollment_id'], array_keys($aggregate));
            if ($attempt->launched_at !== null && ($percent !== null || $seconds !== null || $completion !== null)) {
                $this->analytics->learning('engagement', $enrollment->id, $attempt->course_id, $updatedAt);
            }
            if ($aggregate['completed_at'] !== null && ($previous->completed_at ?? null) === null) {
                $this->analytics->learning('completion', $enrollment->id, $attempt->course_id, Carbon::parse($aggregate['completed_at']));
            }
            $this->badges->evaluate($enrollment->learner_id, $attempt->course_id, $attempt->course_version_id,
                $completion === 'completed' ? 100.0 : $percent, $score);
        }, 3);
    }

    private function number(mixed $value, int $max): ?float
    {
        return (is_float($value) || is_int($value)) && is_finite((float) $value) && $value >= 0 && $value <= $max ? (float) $value : null;
    }

    private function pseudonym(string $id): string
    {
        return hash_hmac('sha256', 'biophlo-scorm-learner:'.$id, Config::string('app.key'));
    }

    private function lockEnrollment(string $id): void
    {
        DB::select('SELECT pg_advisory_xact_lock(772192, hashtext(?))', [$id]);
    }
}
