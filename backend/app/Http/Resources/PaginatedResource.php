<?php

namespace App\Http\Resources;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Validator;

final class PaginatedResource
{
    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'page' => ['sometimes', 'required', 'integer', 'between:1,10000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  class-string<JsonResource>  $resource
     */
    public static function response(Builder $query, Request $request, string $resource): JsonResponse
    {
        return self::fromQuery($query, Validator::make($request->query(), self::rules())->validate(), $resource);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>|QueryBuilder  $query
     * @param  array<string, mixed>  $paging
     * @param  class-string<JsonResource>  $resource
     * @param  array<string, mixed>  $meta
     */
    public static function fromQuery(Builder|QueryBuilder $query, array $paging, string $resource, array $meta = []): JsonResponse
    {
        $page = $query->paginate(perPage: (int) ($paging['per_page'] ?? 50), page: (int) ($paging['page'] ?? 1));

        return response()->json([
            'data' => $resource::collection($page->getCollection()),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ] + $meta,
        ]);
    }
}
