<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use PDOException;

final class ReadinessController
{
    public function __invoke(): JsonResponse
    {
        try {
            $row = DB::connection('pgsql')->selectOne(
                "SELECT current_user AS db_role FROM biophlo.foundation_markers WHERE name = 'api-foundation-v1'",
            );
            $ready = is_object($row) && ($row->db_role ?? null) === 'biophlo_runtime';
        } catch (PDOException) {
            $ready = false;
        }

        return response()->json(
            ['status' => $ready ? 'ok' : 'unavailable'],
            $ready ? 200 : 503,
            ['Cache-Control' => 'no-store, private'],
        );
    }
}
