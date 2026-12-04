<?php

namespace App\Http\Resources;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Validator;

final class AdminListing
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  class-string<JsonResource>  $resource
     */
    public static function response(Builder $query, Request $request, string $resource): JsonResponse
    {
        $paging = Validator::make($request->query(), [
            'page' => ['sometimes', 'required', 'integer', 'between:1,10000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ])->validate();
        $page = $query->paginate(perPage: (int) ($paging['per_page'] ?? 50), page: (int) ($paging['page'] ?? 1));

        return response()->json([
            'data' => $resource::collection($page->getCollection()),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
