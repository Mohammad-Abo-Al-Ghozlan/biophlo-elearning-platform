<?php

namespace App\Http\Controllers;

use App\Actions\Auth\CreateLearner;
use App\Models\User;
use App\Services\Identity\BrowserSessions;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class LearnerSessionController
{
    public function register(Request $request, CreateLearner $create, BrowserSessions $sessions): JsonResponse
    {
        $user = $create->create($request->all());
        DB::transaction(function () use ($request, $user, $sessions): void {
            $sessions->activateLocked($request, User::query()->lockForUpdate()->findOrFail($user->id), false);
        });
        event(new Registered($user));

        return response()->json('', 201);
    }

    public function logout(Request $request, BrowserSessions $sessions): Response
    {
        $sessions->logout($request);

        return response()->noContent();
    }
}
