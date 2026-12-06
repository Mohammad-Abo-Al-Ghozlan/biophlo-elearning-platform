<?php

namespace App\Http;

use App\Http\Resources\PaginatedResource;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PlatformResponses
{
    public static function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    public static function data(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public static function input(Request $request, array $rules): array
    {
        if (array_diff(array_keys($request->all()), array_keys($rules)) !== []) {
            throw ValidationException::withMessages(['fields' => 'The request contains unsupported fields.']);
        }

        return $request->validate($rules);
    }

    /** @param (callable(\stdClass): mixed)|null $map */
    public static function page(Builder $query, Request $request, ?callable $map = null): JsonResponse
    {
        $paging = Validator::make($request->query(), PaginatedResource::rules())->validate();
        $result = $query->paginate(perPage: (int) ($paging['per_page'] ?? 25), page: (int) ($paging['page'] ?? 1));

        return response()->json([
            'data' => $map === null ? $result->items() : array_map($map, $result->items()),
            'meta' => ['page' => $result->currentPage(), 'per_page' => $result->perPage(), 'total' => $result->total()],
        ]);
    }
}
