<?php

namespace App\Http\Controllers;

use App\Enums\ContentMenuKey;
use App\Enums\ContentPageSlug;
use App\Http\Requests\ContentDraftRequest;
use App\Services\SiteSettings;
use App\Services\StructuredContent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class StructuredContentController
{
    public function __construct(private readonly StructuredContent $content) {}

    public function site(Request $request, SiteSettings $settings): JsonResponse
    {
        $data = $this->content->site();
        $brand = array_filter($settings->read('brand'), static fn (mixed $value): bool => $value !== null);
        $input = $request->validate(['locale' => 'sometimes|required|in:en,ar']);
        if ($brand !== []) {
            $data['brand'] = $brand;
        }
        if (isset($input['locale'])) {
            $locale = $settings->locale($input['locale']);
            $text = $settings->translations($locale, ['site.site_name', 'site.meta_title', 'site.meta_description']);
            foreach ($text as $key => $value) {
                $data['brand'][substr($key, 5)] = $value;
            }
            $data['localization'] = ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'fallback' => 'en'];
        }

        return response()->json(['data' => $data]);
    }

    public function page(Request $request, ContentPageSlug $slug, SiteSettings $settings): JsonResponse
    {
        $data = $this->content->publicPage($slug);
        $input = $request->validate(['locale' => 'sometimes|required|in:en,ar']);
        if (isset($input['locale'])) {
            $locale = $settings->locale($input['locale']);
            $key = 'page.'.$slug->value.'.title';
            $data['title'] = $settings->translations($locale, [$key])[$key] ?? $data['title'];
            $data['localization'] = ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'fallback' => 'en'];
        }

        return response()->json(['data' => $data]);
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
