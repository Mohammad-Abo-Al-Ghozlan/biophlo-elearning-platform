<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Identity\AccountTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

final class AccountRecoveryController
{
    private const EMAIL = ['required', 'string', 'ascii', 'email:rfc', 'max:254'];

    public function forgot(Request $request, AccountTokens $tokens): JsonResponse
    {
        $data = $request->validate(['email' => self::EMAIL]);
        $tokens->sendReset(Str::lower(trim($data['email'])));

        return response()->json(['message' => 'If the address is eligible, a reset link will be sent.'], 202);
    }

    public function reset(Request $request, AccountTokens $tokens): Response
    {
        $data = $request->validate([
            'email' => self::EMAIL,
            'token' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'password' => ['required', 'string', 'min:12', 'max:128', 'confirmed'],
        ]);
        $tokens->reset(Str::lower(trim($data['email'])), $data['token'], $data['password']);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function verify(Request $request, AccountTokens $tokens, string $id, string $hash): Response|RedirectResponse
    {
        $actor = $request->user('web');
        $nonce = $request->query('nonce');
        abort_unless($actor instanceof User && is_string($nonce), 403, 'The verification link is invalid.');
        $tokens->verify($actor, $id, $hash, $nonce);

        return ($request->expectsJson() ? response()->noContent() : redirect('/auth/verify-email', 303))
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
