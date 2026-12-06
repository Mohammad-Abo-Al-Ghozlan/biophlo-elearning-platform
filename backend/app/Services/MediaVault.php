<?php

namespace App\Services;

use App\Contracts\BadgeArtworkResolver;
use App\Contracts\MediaScanner;
use App\Enums\MediaScan;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class MediaVault implements BadgeArtworkResolver
{
    public const FORMATS = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    public const LIMIT = 10 * 1024 * 1024;

    private const TABLE = 'biophlo.media';

    private const INTENTS = 'biophlo.upload_intents';

    private const QUARANTINE = 'biophlo-quarantine';

    public function __construct(private readonly AccessPolicy $access, private readonly MediaScanner $scanner) {}

    /** @return array{id: string, expires_at: string} */
    public function intent(User $actor, string $purpose, string $mime, int $size): array
    {
        $this->authorizeUpload($actor, $purpose);
        $document = in_array($purpose, ['private_document', 'support_document'], true);
        if ($document !== ($mime === 'application/pdf') || ((! $document || $purpose === 'support_document') && $size > 2097152)) {
            throw ValidationException::withMessages(['mime_type' => 'Select an accepted format and size for this upload.']);
        }
        $id = (string) Str::uuid7();
        $expires = now()->addMinutes(10)->utc();
        DB::table(self::INTENTS)->insert([
            'id' => $id, 'actor_id' => $actor->id, 'purpose' => $purpose, 'mime_type' => $mime,
            'size_bytes' => $size, 'expires_at' => $expires,
        ]);

        return ['id' => $id, 'expires_at' => $expires->toISOString()];
    }

    /** @return array<string, mixed> */
    public function receive(User $actor, string $id, UploadedFile $file): array
    {
        $written = [];
        try {
            $result = DB::transaction(function () use ($actor, $id, $file, &$written): ?array {
                $intent = DB::table(self::INTENTS)->where('id', $id)->where('actor_id', $actor->id)->lockForUpdate()->first();
                abort_if($intent === null, 404);
                abort_if($intent->status !== 'pending' || DB::table(self::INTENTS)->where('id', $id)
                    ->where('expires_at', '<=', now()->utc())->exists(), 409, 'This upload intent is used or expired.');
                $this->authorizeUpload($actor, $intent->purpose);
                $path = $file->getRealPath();
                $mime = $intent->mime_type;
                $size = (int) $intent->size_bytes;
                if (! $file->isValid() || $path === false || $file->getSize() !== $size || $size > self::LIMIT || ! isset(self::FORMATS[$mime])) {
                    $this->reject();
                }
                $bytes = file_get_contents($path, length: self::LIMIT + 1);
                if (! is_string($bytes) || strlen($bytes) !== $size || ! $this->signatureMatches($bytes, $mime)) {
                    $this->reject();
                }
                $verdict = $this->scanner->scan($path);
                if ($verdict === MediaScan::Rejected) {
                    DB::table(self::INTENTS)->where('id', $id)->update(['status' => 'rejected']);

                    return null;
                }
                $ready = $verdict === MediaScan::Clean || ($mime !== 'application/pdf' && app()->environment(['local', 'testing']));
                $visibility = $intent->purpose === 'public_image' ? 'public' : 'private';
                $key = 'objects/'.$id.'/'.Str::uuid7().'.'.self::FORMATS[$mime];
                $filename = $this->filename($file->getClientOriginalName(), self::FORMATS[$mime]);
                $written[] = [self::QUARANTINE, $key];
                $this->put(self::QUARANTINE, $key, $bytes);
                if ($ready) {
                    $written[] = ['biophlo-'.$visibility, $key];
                    $this->put('biophlo-'.$visibility, $key, $bytes);
                }
                $metadata = [
                    'id' => $id, 'purpose' => $intent->purpose, 'visibility' => $visibility, 'status' => $ready ? 'ready' : 'quarantined',
                    'filename' => $filename, 'mime_type' => $mime, 'size_bytes' => $size,
                ];
                DB::table(self::TABLE)->insert($metadata + ['owner_id' => $actor->id, 'object_key' => $key, 'sha256' => hash('sha256', $bytes)]);
                DB::table(self::INTENTS)->where('id', $id)->update(['status' => 'used']);

                return $metadata;
            });
        } catch (Throwable $error) {
            foreach (array_reverse($written) as [$disk, $key]) {
                $this->cleanup($disk, $key);
            }
            throw $error;
        }
        if ($result === null) {
            $this->reject();
        }
        if ($result['status'] === 'ready') {
            $this->cleanup(self::QUARANTINE, $written[0][1]);
        }

        return $result;
    }

    public function record(string $id, bool $lock = false): ?stdClass
    {
        $query = DB::table(self::TABLE)->where('id', $id)->where('status', 'ready')
            ->whereNull('archived_at')->whereNull('deleted_at');
        if ($lock) {
            $query->sharedLock();
        }

        return $query->first();
    }

    public function canAttachCover(User $actor, string $id): bool
    {
        $record = $this->record($id, lock: true);

        return $record !== null && $record->purpose === 'public_image' && $record->visibility === 'public'
            && $this->canRead($actor, $record);
    }

    public function pdf(string $id, bool $lock = false): ?stdClass
    {
        $record = $this->record($id, $lock);

        return $record !== null && $record->purpose === 'private_document'
            && $record->visibility === 'private' && $record->mime_type === 'application/pdf' ? $record : null;
    }

    public function downloadFile(stdClass $record): StreamedResponse
    {
        return Storage::disk('biophlo-'.$record->visibility)->download($record->object_key, $record->filename, [
            'Content-Type' => $record->mime_type, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store, private',
        ]);
    }

    public function purge(stdClass $record): void
    {
        foreach ([self::QUARANTINE, 'biophlo-'.$record->visibility] as $disk) {
            if (! Storage::disk($disk)->delete($record->object_key)) {
                throw new RuntimeException('Media storage deletion failed.');
            }
        }
    }

    public function rescan(string $id): ?string
    {
        $result = DB::transaction(function () use ($id): ?array {
            $record = DB::table(self::TABLE)->where('id', $id)->where('status', 'quarantined')
                ->whereNull('archived_at')->whereNull('deleted_at')->lockForUpdate()->first();
            if ($record === null) {
                return null;
            }
            $data = $this->verifiedQuarantine($record);
            $status = match ($data['verdict']) {
                MediaScan::Clean => 'ready',
                MediaScan::Rejected => 'rejected',
                MediaScan::Unavailable => 'quarantined',
            };
            if ($status === 'ready') {
                // A retry writes the same digest-checked bytes. A private copy is not served before this commit.
                $this->put('biophlo-'.$record->visibility, $record->object_key, $data['bytes']);
            }
            if ($status !== 'quarantined') {
                DB::table(self::TABLE)->where('id', $id)->update(['status' => $status]);
            }

            return ['status' => $status, 'key' => $record->object_key];
        });
        if (($result['status'] ?? null) === 'ready') {
            $this->cleanup(self::QUARANTINE, $result['key']);
        }

        return $result['status'] ?? null;
    }

    /** @return array{verdict: MediaScan, bytes: string} */
    private function verifiedQuarantine(stdClass $record): array
    {
        $temporary = tmpfile();
        if ($temporary === false) {
            throw new RuntimeException('An isolated scan file is unavailable.');
        }
        try {
            $source = Storage::disk(self::QUARANTINE)->readStream($record->object_key);
            if (! is_resource($source)) {
                throw new RuntimeException('The quarantine object is unavailable.');
            }
            try {
                stream_copy_to_stream($source, $temporary, self::LIMIT + 1);
            } finally {
                fclose($source);
            }
            rewind($temporary);
            $bytes = stream_get_contents($temporary);
            if ($bytes === false || strlen($bytes) !== (int) $record->size_bytes
                || ! hash_equals($record->sha256, hash('sha256', $bytes)) || ! $this->signatureMatches($bytes, $record->mime_type)) {
                return ['verdict' => MediaScan::Rejected, 'bytes' => ''];
            }

            return ['verdict' => $this->scanner->scan(stream_get_meta_data($temporary)['uri']), 'bytes' => $bytes];
        } finally {
            fclose($temporary);
        }
    }

    public function canRead(User $actor, stdClass $record): bool
    {
        if ($record->purpose === 'support_document') {
            return $record->owner_id === $actor->id;
        }

        return $this->access->allows($actor, 'manage-media')
            || ($record->owner_id === $actor->id && $this->access->allows($actor, 'manage-own-media'));
    }

    public function lookup(Authenticatable $actor, string $mediaId): ?array
    {
        if (! $actor instanceof User) {
            return null;
        }
        $record = $this->record($mediaId, lock: true);
        if ($record === null || $record->purpose !== 'badge_artwork' || ! $this->canRead($actor, $record)) {
            return null;
        }

        return ['mime_type' => $record->mime_type, 'size_bytes' => (int) $record->size_bytes, 'ready' => true];
    }

    private function authorizeUpload(User $actor, string $purpose): void
    {
        if ($purpose === 'support_document') {
            abort_unless($this->access->allows($actor, 'use-learning') || $this->access->allows($actor, 'manage-support'), 403);

            return;
        }
        abort_unless($this->access->allows($actor, 'manage-media')
            || ($purpose !== 'public_image' && $this->access->allows($actor, 'manage-own-media')), 403);
    }

    private function signatureMatches(string $bytes, string $mime): bool
    {
        if ((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $mime) {
            return false;
        }
        if ($mime === 'application/pdf') {
            return str_starts_with($bytes, '%PDF-') && preg_match('/%%EOF[\r\n\t ]*\z/', substr($bytes, -128)) === 1;
        }
        $image = @getimagesizefromstring($bytes);
        if ($image === false || $image['mime'] !== $mime || $image[0] > 8192 || $image[1] > 8192 || $image[0] * $image[1] > 20000000) {
            return false;
        }

        return match ($mime) {
            'image/png' => str_ends_with($bytes, "IEND\xae\x42\x60\x82"),
            'image/jpeg' => str_ends_with($bytes, "\xff\xd9"),
            'image/webp' => strlen($bytes) > 12 && substr($bytes, 8, 4) === 'WEBP'
                && (unpack('Vsize', substr($bytes, 4, 4))['size'] ?? -8) + 8 === strlen($bytes),
            default => false,
        };
    }

    private function filename(string $original, string $extension): string
    {
        $name = Str::ascii(pathinfo(str_replace('\\', '/', $original), PATHINFO_FILENAME));
        $name = trim((string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', $name), '-_');

        return substr($name !== '' ? $name : 'biophlo-file', 0, 70).'.'.$extension;
    }

    private function put(string $disk, string $key, string $bytes): void
    {
        $store = Storage::disk($disk);
        if ($store instanceof AwsS3V3Adapter) {
            $buckets = array_map(fn (string $purpose): mixed => config('filesystems.disks.biophlo-'.$purpose.'.bucket'), ['public', 'private', 'quarantine']);
            if (collect($buckets)->contains(fn (mixed $bucket): bool => ! is_string($bucket) || $bucket === '')
                || count(array_unique($buckets)) !== 3) {
                throw new RuntimeException('Three distinct storage buckets are required.');
            }
            // Leave object ACLs unset; the server-only bucket policy owns access.
            $store->getClient()->putObject(['Bucket' => config('filesystems.disks.'.$disk.'.bucket'), 'Key' => $key, 'Body' => $bytes]);

            return;
        }
        if (! $store->put($key, $bytes, ['visibility' => 'private'])) {
            throw new RuntimeException('Storage upload failed.');
        }
    }

    private function cleanup(string $disk, string $key): void
    {
        try {
            Storage::disk($disk)->delete($key);
        } catch (Throwable) {
            Log::warning('A media object needs storage reconciliation.');
        }
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['file' => 'The upload did not pass verification.']);
    }
}
