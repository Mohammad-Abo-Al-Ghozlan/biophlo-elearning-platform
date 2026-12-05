<?php

namespace App\Services;

use App\Enums\LibraryKind;
use App\Models\Course;
use App\Models\Taxonomy;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class ResourceLibrary
{
    public const MANAGE = 'manage-library';

    public function __construct(private readonly MediaVault $vault, private readonly AccessPolicy $access) {}

    public function query(LibraryKind $library, bool $public = false): Builder
    {
        $query = DB::table($library->table())->select('*')->selectRaw('CAST(? AS text) AS library', [$library->value]);
        if ($public) {
            $query->where('visibility', 'public')->where('status', 'published');
        }

        return $query;
    }

    /** @param array<string, mixed> $fields */
    public function save(LibraryKind $library, User $actor, array $fields, ?string $id = null): stdClass
    {
        return DB::transaction(function () use ($library, $actor, $fields, $id): stdClass {
            $query = DB::table($library->table());
            $existing = $id === null ? null : (clone $query)->where('id', $id)->lockForUpdate()->first();
            abort_if($id !== null && $existing === null, 404);
            abort_if($existing !== null && $existing->status !== 'draft', 409, 'Only drafts can be edited.');

            foreach ($library->taxonomies() as $field => $type) {
                if (isset($fields[$field])) {
                    $fields[$field] = strtolower($fields[$field]);
                    if ($fields[$field] !== ($existing->{$field} ?? null) && Taxonomy::query()->whereKey($fields[$field])
                        ->where('type', $type->value)->where('is_active', true)->sharedLock()->first(['id']) === null) {
                        throw ValidationException::withMessages([$field => 'Select an active taxonomy of the expected type.']);
                    }
                }
            }
            if (isset($fields['course_id'])) {
                $fields['course_id'] = strtolower($fields['course_id']);
                if (Course::query()->sharedLock()->find($fields['course_id'], ['id']) === null) {
                    throw ValidationException::withMessages(['course_id' => 'Select an existing course.']);
                }
            }
            foreach ($library->files() as [$field]) {
                if (isset($fields[$field])) {
                    $fields[$field] = strtolower($fields[$field]);
                    if ($fields[$field] !== ($existing->{$field} ?? null)) {
                        $this->validateFile($actor, $field, $fields[$field]);
                    }
                }
            }
            if ($library === LibraryKind::Paper) {
                $updated = $fields + (array) $existing;
                if (isset($updated['paper_media_id'], $updated['mark_scheme_media_id']) && $updated['paper_media_id'] === $updated['mark_scheme_media_id']) {
                    throw ValidationException::withMessages(['mark_scheme_media_id' => 'Use a separate file for the mark scheme.']);
                }
            }

            $fields['updated_at'] = now()->toIso8601String();
            try {
                if ($existing === null) {
                    $id = (string) Str::uuid7();
                    $query->insert($fields + ['id' => $id, 'created_at' => $fields['updated_at']]);
                } else {
                    $query->where('id', $id)->update($fields + ['access_revision' => (string) Str::uuid7()]);
                }
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['slug' => 'This slug is already in use.']);
            }

            return $this->query($library)->where('id', $id)->firstOrFail();
        });
    }

    public function transition(LibraryKind $library, User $actor, string $id, string $action): stdClass
    {
        return DB::transaction(function () use ($library, $actor, $id, $action): stdClass {
            $query = $this->query($library)->where('id', $id);
            $item = (clone $query)->lockForUpdate()->firstOrFail();
            $status = $action === 'publish' ? 'published' : $action;
            if ($item->status === $status) {
                return $item;
            }

            if ($status === 'published') {
                abort_unless($item->status === 'draft', 409, 'Return this item to draft before publishing.');
                $this->validatePublication($library, $actor, $item);
            }
            $at = now()->toIso8601String();
            $query->update([
                'status' => $status, 'updated_at' => $at, 'published_at' => $status === 'published' ? $at : null,
                'access_revision' => (string) Str::uuid7(),
            ]);

            return $query->firstOrFail();
        });
    }

    public function delete(LibraryKind $library, string $id): void
    {
        DB::transaction(function () use ($library, $id): void {
            $query = DB::table($library->table())->where('id', $id);
            $item = (clone $query)->lockForUpdate()->firstOrFail();
            abort_if($item->status === 'published', 409, 'Archive this item or return it to draft before deleting.');
            $query->delete();
        });
    }

    /** @return array{file: stdClass, label: string, public: bool, revision: string} */
    public function download(LibraryKind $library, string $id, string $kind, ?User $viewer): array
    {
        $item = $this->query($library)->where('id', $id)->where('status', '<>', 'archived')->first();
        $slot = $library->files()[$kind] ?? null;
        abort_if($item === null || $slot === null, 404);
        [$field, $label] = $slot;
        abort_if($item->{$field} === null || $item->{$label} === null, 404);
        $file = $this->vault->pdf($item->{$field});
        abort_if($file === null, 404);
        $public = $item->status === 'published' && $item->visibility === 'public';
        abort_unless($public || ($viewer !== null && $this->access->allows($viewer, self::MANAGE)
            && $this->vault->canRead($viewer, $file)), 404);

        return ['file' => $file, 'label' => $item->{$label}, 'public' => $public, 'revision' => $item->access_revision];
    }

    private function validatePublication(LibraryKind $library, User $actor, stdClass $item): void
    {
        $errors = [];
        if ($library === LibraryKind::Paper) {
            foreach (['exam_board_id', 'subject_id', 'level_id', 'year', 'session', 'paper_code', 'paper_media_id'] as $field) {
                if ($item->{$field} === null) {
                    $errors[$field] = 'This field is required to publish a past paper.';
                }
            }
        } elseif ($item->body === null && $item->asset_media_id === null) {
            $errors['body'] = 'Add readable content or attach a PDF before publishing.';
        }
        foreach ($library->files() as [$field, $label]) {
            if ($item->{$field} !== null && $item->{$label} === null) {
                $errors[$label] = 'Enter a descriptive label for this file.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        foreach ($library->files() as [$field]) {
            if ($item->{$field} !== null) {
                $this->validateFile($actor, $field, $item->{$field});
            }
        }
    }

    private function validateFile(User $actor, string $field, string $id): void
    {
        $file = $this->vault->pdf($id, lock: true);
        if ($file === null || ! $this->vault->canRead($actor, $file)) {
            throw ValidationException::withMessages([$field => 'Select an approved PDF you can access.']);
        }
    }
}
