<?php

namespace App\Services;

use App\Http\ApiErrorResponse;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

final class MediaLibrary
{
    public function __construct(private readonly AccessPolicy $access, private readonly MediaVault $vault) {}

    public function visibleTo(User $actor): Builder
    {
        return $this->scoped($actor)->whereNull('deleted_at')->select([
            'id', 'filename', 'mime_type', 'size_bytes', 'purpose', 'visibility', 'status',
            'alt_text', 'tags', 'archived_at', 'created_at',
        ])->selectSub(DB::table('biophlo.media_references')->whereColumn('media_id', 'biophlo.media.id')->selectRaw('count(*)'), 'reference_count');
    }

    /** @param array<string, mixed> $fields */
    public function update(User $actor, string $id, array $fields): stdClass
    {
        return DB::transaction(function () use ($actor, $id, $fields): stdClass {
            $query = $this->scoped($actor)->where('id', $id)->whereNull('deleted_at');
            $record = (clone $query)->lockForUpdate()->first();
            abort_if($record === null, 404);
            $changes = [];
            if (array_key_exists('alt_text', $fields)) {
                $changes['alt_text'] = $fields['alt_text'];
            }
            if (isset($fields['tags'])) {
                $changes['tags'] = json_encode($fields['tags'], JSON_THROW_ON_ERROR);
            }
            if (isset($fields['archived'])) {
                $archive = (bool) $fields['archived'];
                if ($archive && $record->archived_at === null) {
                    $this->requireUnreferenced($id);
                }
                $changes['archived_at'] = $archive ? ($record->archived_at ?? now()->toIso8601String()) : null;
            }
            if ($changes !== []) {
                $query->update($changes);
            }

            return $this->visibleTo($actor)->where('id', $id)->firstOrFail();
        });
    }

    public function destroy(User $actor, string $id): void
    {
        $record = DB::transaction(function () use ($actor, $id): stdClass {
            $query = $this->scoped($actor)->where('id', $id);
            $record = (clone $query)->lockForUpdate()->first();
            abort_if($record === null, 404);
            $this->requireUnreferenced($id);
            if ($record->deleted_at === null) {
                $query->update(['deleted_at' => now()->toIso8601String()]);
            }

            return $record;
        });

        // Mark it unavailable before touching storage. Repeating DELETE can finish a partial purge.
        try {
            $this->vault->purge($record);
        } catch (Throwable $error) {
            report($error);
            abort(503, 'Media storage is unavailable.');
        }
        $this->scoped($actor)->where('id', $id)->whereNotNull('deleted_at')->delete();
    }

    private function scoped(User $actor): Builder
    {
        $query = DB::table('biophlo.media')->where('purpose', '<>', 'support_document');
        if (! $this->access->allows($actor, 'manage-media')) {
            abort_unless($this->access->allows($actor, 'manage-own-media'), 403);
            $query->where('owner_id', $actor->id);
        }

        return $query;
    }

    private function requireUnreferenced(string $id): void
    {
        if (DB::table('biophlo.media_references')->where('media_id', $id)->exists()
            || DB::table('biophlo.badge_awards')->where('image_media_id', $id)->exists()
            || DB::table('biophlo.user_profiles')->where('avatar_media_id', $id)->exists()
            || DB::table('biophlo.course_previews')->where('media_id', $id)->exists()
            || DB::table('biophlo.discussion_posts')->where('attachment_id', $id)->exists()
            || DB::table('biophlo.site_settings')->where('section', 'brand')->where(fn (Builder $query) => $query
                ->where('settings->logo_media_id', $id)->orWhere('settings->favicon_media_id', $id)->orWhere('settings->social_media_id', $id))->exists()) {
            throw new HttpResponseException(ApiErrorResponse::conflict('media_in_use', 'This media asset is referenced.'));
        }
    }
}
