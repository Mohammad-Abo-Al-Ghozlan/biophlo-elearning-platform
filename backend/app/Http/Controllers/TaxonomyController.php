<?php

namespace App\Http\Controllers;

use App\Enums\TaxonomyType;
use App\Http\Requests\TaxonomyWriteRequest;
use App\Http\Resources\TaxonomyResource;
use App\Models\Taxonomy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class TaxonomyController
{
    public function index(Request $request): JsonResponse
    {
        $filters = Validator::make($request->query(), [
            'type' => ['sometimes', 'required', Rule::enum(TaxonomyType::class)],
        ])->validate();

        $query = Taxonomy::query()->where('is_active', true);
        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        return $this->listing($query, $request);
    }

    public function adminIndex(Request $request, TaxonomyType $type): JsonResponse
    {
        return $this->listing(Taxonomy::query()->where('type', $type->value), $request);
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

            return response()->json([
                'code' => 'taxonomy_in_use',
                'message' => 'This taxonomy value is in use. Archive it instead.',
            ], 409);
        }

        abort_if($deleted === 0, 404);

        return response()->noContent();
    }

    /** @param Builder<Taxonomy> $query */
    private function listing(Builder $query, Request $request): JsonResponse
    {
        $paging = Validator::make($request->query(), [
            'page' => ['sometimes', 'required', 'integer', 'between:1,10000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ])->validate();

        $page = $query->orderBy('type')->orderBy('sort_order')->orderBy('slug')
            ->paginate(perPage: (int) ($paging['per_page'] ?? 50), page: (int) ($paging['page'] ?? 1));

        return response()->json([
            'data' => TaxonomyResource::collection($page->getCollection()),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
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
