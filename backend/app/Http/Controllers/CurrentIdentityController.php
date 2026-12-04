<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CurrentIdentityController
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        $roles = DB::table('biophlo.user_roles as memberships')
            ->join('biophlo.roles as roles', 'roles.id', '=', 'memberships.role_id')
            ->where('memberships.user_id', $user->id)
            ->orderBy('roles.key')
            ->pluck('roles.key');

        return response()->json(['data' => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => true,
            'roles' => $roles->all(),
        ]]);
    }
}
