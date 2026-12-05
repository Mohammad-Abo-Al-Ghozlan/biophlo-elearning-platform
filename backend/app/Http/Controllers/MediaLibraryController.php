<?php

namespace App\Http\Controllers;

use App\Http\Requests\MediaMetadataRequest;
use App\Http\Resources\MediaMetadataResource;
use App\Http\Resources\MediaReferenceResource;
use App\Http\Resources\PaginatedResource;
use App\Models\User;
use App\Services\MediaLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class MediaLibraryController
{
    public function __construct(private readonly MediaLibrary $library) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->library->visibleTo($this->actor($request));
        $filters = Validator::make($request->query(), [
            ...PaginatedResource::rules(),
            'q' => ['nullable', 'string', 'max:120', 'regex:/\A[^\x00]*\z/u'],
            'kind' => ['sometimes', 'required', 'in:image,document'],
            'status' => ['sometimes', 'required', 'in:ready,quarantined,rejected,archived'],
            'tag' => ['sometimes', 'required', 'string', 'max:40', MediaMetadataRequest::TAG],
        ])->validate();

        if (($filters['status'] ?? null) === 'archived') {
            $query->whereNotNull('archived_at');
        } else {
            $query->whereNull('archived_at');
            if (isset($filters['status'])) {
                $query->where('status', $filters['status']);
            }
        }
        if (isset($filters['q'])) {
            $query->whereRaw("strpos(lower(concat_ws(' ', filename, alt_text)), lower(?)) > 0", [$filters['q']]);
        }
        if (isset($filters['kind'])) {
            $query->where('mime_type', $filters['kind'] === 'image' ? 'like' : 'not like', 'image/%');
        }
        if (isset($filters['tag'])) {
            $query->whereJsonContains('tags', [$filters['tag']]);
        }

        return PaginatedResource::fromQuery($query->orderByDesc('created_at')->orderByDesc('id'), $filters, MediaMetadataResource::class);
    }

    public function show(Request $request, string $id): MediaMetadataResource
    {
        $record = $this->library->visibleTo($this->actor($request))->where('id', $id)->first();
        abort_if($record === null, 404);

        return new MediaMetadataResource($record);
    }

    public function update(MediaMetadataRequest $request, string $id): MediaMetadataResource
    {
        return new MediaMetadataResource($this->library->update($this->actor($request), $id, $request->validated()));
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->library->destroy($this->actor($request), $id);

        return response()->noContent();
    }

    public function references(Request $request, string $id): JsonResponse
    {
        abort_unless($this->library->visibleTo($this->actor($request))->where('id', $id)->exists(), 404);
        $filters = Validator::make($request->query(), PaginatedResource::rules())->validate();
        $query = DB::table('biophlo.media_references')->where('media_id', $id)->orderBy('id');

        return PaginatedResource::fromQuery($query, $filters, MediaReferenceResource::class);
    }

    private function actor(Request $request): User
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
