<?php

namespace App\Http\Controllers;

use App\Enums\ContentMenuKey;
use App\Enums\ContentPageSlug;
use App\Http\Requests\ContentDraftRequest;
use App\Services\StructuredContent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class StructuredContentController
{
    public function __construct(private readonly StructuredContent $content) {}

    public function site(): JsonResponse
    {
        return response()->json(['data' => $this->content->site()]);
    }

    public function page(ContentPageSlug $slug): JsonResponse
    {
        return response()->json(['data' => $this->content->publicPage($slug)]);
    }

    public function inventory(): JsonResponse
    {
        return response()->json(['data' => $this->content->inventory()]);
    }

    public function draftPage(ContentPageSlug $slug): JsonResponse
    {
        return response()->json(['data' => $this->content->draftPage($slug)]);
    }

    public function savePage(ContentDraftRequest $request, ContentPageSlug $slug): JsonResponse
    {
        return response()->json(['data' => $this->content->savePage($slug, $request->validated())]);
    }

    public function publishPage(Request $request, ContentPageSlug $slug): JsonResponse
    {
        return response()->json(['data' => $this->content->publishPage($slug, $this->publishVersion($request))]);
    }

    public function draftMenu(ContentMenuKey $menuKey): JsonResponse
    {
        return response()->json(['data' => $this->content->draftMenu($menuKey)]);
    }

    public function saveMenu(ContentDraftRequest $request, ContentMenuKey $menuKey): JsonResponse
    {
        return response()->json(['data' => $this->content->saveMenu($menuKey, $request->validated())]);
    }

    public function publishMenu(Request $request, ContentMenuKey $menuKey): JsonResponse
    {
        return response()->json(['data' => $this->content->publishMenu($menuKey, $this->publishVersion($request))]);
    }

    private function publishVersion(Request $request): int
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1', 'max:2147483647']]);
        $extra = array_diff(array_keys($request->all()), ['version']);
        if ($extra !== []) {
            throw ValidationException::withMessages(array_fill_keys($extra, 'Publish accepts only the draft version.'));
        }

        return (int) $data['version'];
    }
}
