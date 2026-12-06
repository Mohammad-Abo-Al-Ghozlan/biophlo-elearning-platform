<?php

namespace App\Services\Runtime;

use App\Contracts\LearningRuntime;
use App\Contracts\MediaScanner;
use App\Enums\MediaScan;
use App\Models\User;
use App\Services\LearningAccess;
use App\Services\SecurityAudit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Throwable;

final class PackageImports
{
    public function __construct(
        private readonly ScormArchive $inspector,
        private readonly MediaScanner $scanner,
        private readonly LearningRuntime $runtime,
        private readonly LearningAccess $access,
        private readonly SecurityAudit $audit,
    ) {}

    public static function courseKey(string $packageId): string
    {
        return 'biophlo-'.$packageId;
    }

    public function queue(User $actor, string $courseId, UploadedFile $file): stdClass
    {
        $path = $file->getRealPath();
        abort_unless($file->isValid() && $path !== false && $file->getSize() <= ScormArchive::MAX_BYTES, 422);
        $standard = $this->inspector->standard($path);
        $digest = hash_file('sha256', $path);
        abort_unless(is_string($digest), 422);
        $id = (string) Str::uuid7();
        $disk = Storage::disk('biophlo-quarantine');
        $stored = false;
        try {
            return DB::transaction(function () use ($actor, $courseId, $id, $standard, $digest, $path, $disk, &$stored): stdClass {
                DB::table('biophlo.courses')->where('id', $courseId)->lockForUpdate()->firstOrFail(['id']);
                $query = DB::table('biophlo.package_versions');
                $existing = (clone $query)->where(['course_id' => $courseId, 'sha256' => $digest])->first();
                if ($existing !== null) {
                    return $existing;
                }
                $stream = fopen($path, 'rb');
                if (! is_resource($stream)) {
                    throw new RuntimeException('Package could not be read.');
                }
                try {
                    $stored = true;
                    if (! $disk->put($this->key($id), $stream)) {
                        throw new RuntimeException('Package could not be quarantined.');
                    }
                } finally {
                    fclose($stream);
                }
                $query->insert(['id' => $id, 'course_id' => $courseId, 'created_by' => $actor->id, 'standard' => $standard, 'sha256' => $digest]);
                $this->audit->write('runtime.package_queued', $actor->id, $id, ['course_id' => $courseId]);

                return $query->where('id', $id)->firstOrFail();
            });
        } catch (Throwable $error) {
            if ($stored) {
                $disk->delete($this->key($id));
            }
            throw $error;
        }
    }

    public function select(User $actor, string $packageId, string $releaseId): void
    {
        DB::transaction(function () use ($actor, $packageId, $releaseId): void {
            $package = DB::table('biophlo.package_versions')->where('id', $packageId)->where('state', 'ready')->firstOrFail();
            DB::table('biophlo.courses')->where('id', $package->course_id)->lockForUpdate()->firstOrFail(['id']);
            $release = $this->access->release($package->course_id);
            abort_unless($release->id === $releaseId, 409, 'Only the current published release may select a package.');
            DB::table('biophlo.course_runtime_links')->upsert([
                'course_version_id' => $releaseId, 'course_id' => $package->course_id, 'package_id' => $packageId,
            ], ['course_version_id'], ['package_id']);
            $this->audit->write('runtime.package_selected', $actor->id, $packageId, ['release_id' => $releaseId]);
        });
    }

    public function processOne(): bool
    {
        $table = DB::table('biophlo.package_versions');
        $package = DB::transaction(function () use ($table): ?stdClass {
            $row = (clone $table)->whereIn('state', ['queued', 'importing'])->whereRaw('run_after <= statement_timestamp()')
                ->orderBy('run_after')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($row !== null) {
                (clone $table)->where('id', $row->id)->update(['run_after' => now()->addMinutes(5)->utc()]);
            }

            return $row;
        });
        if ($package === null) {
            return false;
        }
        $course = self::courseKey($package->id);
        try {
            $result = $package->provider_job_id !== null
                ? $this->runtime->importStatus($course, $package->provider_job_id)
                : $this->beginImport($package, $course);
            $state = $result['state'] === 'pending' ? 'importing' : $result['state'];
            $table->where('id', $package->id)->update([
                'state' => $state, 'provider_version' => $result['version'] ?? null,
                'provider_job_id' => $result['job'] ?? $package->provider_job_id,
                'run_after' => now()->addSeconds(30)->utc(),
                'failures' => 0, 'failure_code' => $result['failure'] ?? ($state === 'failed' ? 'provider_rejected' : null),
            ]);
        } catch (Throwable $error) {
            $failures = (int) $package->failures + 1;
            $table->where('id', $package->id)->update([
                'failures' => $failures, 'state' => $failures >= 8 ? 'failed' : $package->state,
                'failure_code' => 'import_unavailable', 'run_after' => now()->addSeconds(min(3600, 30 * 2 ** $failures))->utc(),
            ]);
            report($error);
        }

        return true;
    }

    /** @return array{state: string, version?: int, job?: string, failure?: string} */
    private function beginImport(stdClass $package, string $course): array
    {
        if ($package->failures > 0 && ($version = $this->runtime->importedVersion($course)) !== null) {
            return ['state' => 'ready', 'version' => $version];
        }
        $remote = Storage::disk('biophlo-quarantine')->readStream($this->key($package->id));
        $file = tmpfile();
        if (! is_resource($remote) || ! is_resource($file)) {
            throw new RuntimeException('Quarantine file unavailable.');
        }
        try {
            $bytes = stream_copy_to_stream($remote, $file, ScormArchive::MAX_BYTES + 1);
            $path = stream_get_meta_data($file)['uri'];
            if ($bytes === false || $bytes > ScormArchive::MAX_BYTES || hash_file('sha256', $path) !== $package->sha256) {
                return ['state' => 'failed', 'failure' => 'integrity_mismatch'];
            }
            $verdict = $this->scanner->scan($path);
            if ($verdict === MediaScan::Rejected) {
                return ['state' => 'failed', 'failure' => 'scan_rejected'];
            }
            if ($verdict !== MediaScan::Clean) {
                throw new RuntimeException('Package scanner unavailable.');
            }
            rewind($file);

            return ['state' => 'pending', 'job' => $this->runtime->import($course, $file)];
        } finally {
            fclose($remote);
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    private function key(string $id): string
    {
        return 'scorm/'.$id.'.zip';
    }
}
