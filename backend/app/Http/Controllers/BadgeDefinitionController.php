<?php

namespace App\Http\Controllers;

use App\Contracts\BadgeArtworkResolver;
use App\Http\Requests\BadgeDefinitionRequest;
use App\Http\Resources\BadgeDefinitionResource;
use App\Http\Resources\PaginatedResource;
use App\Models\BadgeDefinition;
use App\Models\Course;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BadgeDefinitionController
{
    public function index(Request $request): JsonResponse
    {
        return PaginatedResource::response(BadgeDefinition::query()->orderBy('name')->orderBy('id'), $request, BadgeDefinitionResource::class);
    }

    public function store(BadgeDefinitionRequest $request): JsonResponse
    {
        $badge = DB::transaction(function () use ($request): BadgeDefinition {
            $this->validateCourse($request);

            return $this->save(new BadgeDefinition, $request);
        });

        return (new BadgeDefinitionResource($badge))->response()->setStatusCode(201);
    }

    public function show(string $id): BadgeDefinitionResource
    {
        return new BadgeDefinitionResource(BadgeDefinition::query()->findOrFail($id));
    }

    public function update(BadgeDefinitionRequest $request, string $id): BadgeDefinitionResource
    {
        $badge = DB::transaction(function () use ($request, $id): BadgeDefinition {
            $this->validateCourse($request);
            $badge = BadgeDefinition::query()->lockForUpdate()->findOrFail($id);
            abort_if($badge->retired_at !== null, 409, 'Retired badge definitions are read-only.');

            return $this->save($badge, $request);
        });

        return new BadgeDefinitionResource($badge);
    }

    public function destroy(string $id): Response
    {
        DB::transaction(function () use ($id): void {
            $badge = BadgeDefinition::query()->lockForUpdate()->findOrFail($id);
            if ($badge->retired_at === null) {
                $badge->active = false;
                $badge->retired_at = $badge->freshTimestamp();
                $badge->save();
            }
        });

        return response()->noContent();
    }

    private function validateCourse(BadgeDefinitionRequest $request): void
    {
        $courseId = $request->validated('course_id');
        if ($courseId !== null && Course::query()->sharedLock()->find($courseId, ['id']) === null) {
            throw ValidationException::withMessages(['course_id' => 'Select an existing course.']);
        }
    }

    private function save(BadgeDefinition $badge, BadgeDefinitionRequest $request): BadgeDefinition
    {
        $fields = $request->validated();
        if (isset($fields['image_media_id'])) {
            $fields['image_media_id'] = strtolower($fields['image_media_id']);
        }
        $badge->fill(Arr::except($fields, ['criteria']));
        if (isset($fields['criteria'])) {
            $badge->criterion_type = $fields['criteria']['type'];
            $badge->min_completion_percent = $fields['criteria']['min_completion_percent'] ?? null;
            $badge->min_final_score_percent = $fields['criteria']['min_final_score_percent'] ?? null;
        }

        if (! $badge->exists || $badge->isDirty('image_media_id') || ($badge->active && $badge->isDirty('active'))) {
            $this->validateImage($request, $badge->image_media_id);
        }
        $badge->save();

        return $badge->refresh();
    }

    private function validateImage(Request $request, string $imageId): void
    {
        $actor = $request->user();
        abort_unless($actor instanceof Authenticatable, 401);
        abort_unless(app()->bound(BadgeArtworkResolver::class), 503, 'Badge artwork validation is unavailable.');
        $image = app(BadgeArtworkResolver::class)->lookup($actor, $imageId);

        if ($image === null || ! $image['ready']
            || ! in_array($image['mime_type'], ['image/png', 'image/jpeg', 'image/webp'], true)
            || $image['size_bytes'] < 1 || $image['size_bytes'] > 2 * 1024 * 1024) {
            throw ValidationException::withMessages(['image_media_id' => 'Select an approved PNG, JPEG or WebP image up to 2 MiB.']);
        }
    }
}
