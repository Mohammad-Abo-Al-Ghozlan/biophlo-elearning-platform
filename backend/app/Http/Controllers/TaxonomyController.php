<?php

namespace App\Http\Controllers;

use App\Enums\TaxonomyType;
use App\Http\ApiErrorResponse;
use App\Http\Requests\TaxonomyIndexRequest;
use App\Http\Requests\TaxonomyWriteRequest;
use App\Http\Resources\PaginatedResource;
use App\Http\Resources\TaxonomyResource;
use App\Models\Taxonomy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TaxonomyController
{
    public function index(TaxonomyIndexRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = Taxonomy::query()->where('is_active', true);
        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        return $this->listing($query, $filters);
    }

    public function adminIndex(TaxonomyIndexRequest $request, TaxonomyType $type): JsonResponse
    {
        return $this->listing(Taxonomy::query()->where('type', $type->value), $request->validated());
    }

    public function show(TaxonomyType $type, string $id): TaxonomyResource
    {
        $taxonomy = $this->item($type, $id)->first();
        abort_if($taxonomy === null, 404);

        return new TaxonomyResource($taxonomy);
    }

    public function store(TaxonomyWriteRequest $request, TaxonomyType $type): JsonResponse
    {
        $taxonomy = new Taxonomy;
        $taxonomy->type = $type;
        $this->save($taxonomy, $request->validated());

        return (new TaxonomyResource($taxonomy))->response()->setStatusCode(201);
    }

    public function update(TaxonomyWriteRequest $request, TaxonomyType $type, string $id): TaxonomyResource
    {
        $taxonomy = DB::transaction(function () use ($request, $type, $id): Taxonomy {
            // Serialize edits with deletion so an edit cannot return success for a removed row.
            $taxonomy = $this->item($type, $id)->lockForUpdate()->first();
            abort_if($taxonomy === null, 404);
            $this->save($taxonomy, $request->validated());

            return $taxonomy;
        });

        return new TaxonomyResource($taxonomy);
    }

    public function destroy(TaxonomyType $type, string $id): JsonResponse|Response
    {
        try {
            $deleted = $this->item($type, $id)->delete();
        } catch (QueryException $exception) {
            // Use the restrictive FK, not a preflight count that can race with a new reference.
            if ((string) $exception->getCode() !== '23503') {
                throw $exception;
            }

            return ApiErrorResponse::conflict('taxonomy_in_use', 'This taxonomy value is in use. Archive it instead.');
        }

        abort_if($deleted === 0, 404);

        return response()->noContent();
    }

    /**
     * @param  Builder<Taxonomy>  $query
     * @param  array<string, mixed>  $paging
     */
    private function listing(Builder $query, array $paging): JsonResponse
    {
        $query->orderBy('type')->orderBy('sort_order')->orderBy('slug');

        return PaginatedResource::fromQuery($query, $paging, TaxonomyResource::class);
    }

    /** @return Builder<Taxonomy> */
    private function item(TaxonomyType $type, string $id): Builder
    {
        return Taxonomy::query()->where('type', $type->value)->whereKey($id);
    }

    /** @param array<string, mixed> $fields */
    private function save(Taxonomy $taxonomy, array $fields): void
    {
        try {
            $taxonomy->fill($fields)->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'This slug is already used for this taxonomy type.']);
        }
    }
}
