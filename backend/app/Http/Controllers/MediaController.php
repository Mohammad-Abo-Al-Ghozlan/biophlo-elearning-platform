<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\MediaVault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MediaController
{
    public function __construct(private readonly MediaVault $vault) {}

    public function create(Request $request): JsonResponse
    {
        $data = $request->validate([
            'purpose' => ['required', 'in:badge_artwork,public_image,private_document'],
            'mime_type' => ['required', 'string', Rule::in(array_keys(MediaVault::FORMATS))],
            'size_bytes' => ['required', 'integer', 'between:1,'.MediaVault::LIMIT],
        ]);
        $intent = $this->vault->intent($this->actor($request), $data['purpose'], $data['mime_type'], (int) $data['size_bytes']);
        $intent['upload_url'] = route('media.upload.receive', ['id' => $intent['id']], absolute: false);

        return response()->json(['data' => $intent], 201);
    }

    public function receive(Request $request, string $id): JsonResponse
    {
        $input = $request->validate(['file' => ['required', 'file', 'max:10240']]);
        $file = $input['file'];
        abort_unless($file instanceof UploadedFile, 422);
        $result = $this->vault->receive($this->actor($request), $id, $file);

        return response()->json(['data' => $result], $result['status'] === 'ready' ? 201 : 202);
    }

    public function download(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request);
        $record = $this->vault->record($id);
        abort_unless($record !== null && $this->vault->canRead($actor, $record), 404);
        $expires = now()->addMinutes(5);
        $url = URL::temporarySignedRoute('media.file', $expires, ['id' => $id, 'viewer' => $actor->id], absolute: false);

        return response()->json(['data' => ['url' => rtrim(Config::string('app.url'), '/').$url, 'expires_at' => $expires->toISOString()]]);
    }

    public function file(Request $request, string $id): StreamedResponse
    {
        $actor = $this->actor($request);
        $record = $this->vault->record($id);
        abort_unless($record !== null && $request->query('viewer') === $actor->id && $this->vault->canRead($actor, $record), 404);

        return Storage::disk('biophlo-'.$record->visibility)->download($record->object_key, $record->filename, [
            'Content-Type' => $record->mime_type, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store, private',
        ]);
    }

    public function publicImage(string $id): StreamedResponse
    {
        $record = $this->vault->record($id);
        abort_unless($record !== null && $record->visibility === 'public' && $record->purpose === 'public_image', 404);

        return Storage::disk('biophlo-public')->response($record->object_key, $record->filename, ['Content-Type' => $record->mime_type]);
    }

    private function actor(Request $request): User
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
