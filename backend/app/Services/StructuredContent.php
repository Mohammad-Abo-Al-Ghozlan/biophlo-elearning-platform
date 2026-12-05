<?php

namespace App\Services;

use App\Enums\ContentMenuKey;
use App\Enums\ContentPageSlug;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

final class StructuredContent
{
    public const MANAGE = 'manage-content';

    /** @return array<string, mixed> */
    public function site(): array
    {
        $menus = DB::table('biophlo.menus')->whereNotNull('published_version')->pluck('published_content', 'key');

        return [
            'navigation' => $this->decode($menus->get('navigation')) ?? ['links' => []],
            'footer' => $this->decode($menus->get('footer')) ?? ['groups' => [], 'copyright' => null],
        ];
    }

    /** @return array<string, mixed> */
    public function publicPage(ContentPageSlug $slug): array
    {
        $page = $this->page($slug)->whereNotNull('published_version')->first(['published_version', 'published_content', 'published_at']);
        abort_if($page === null, 404);

        return $this->pageIdentity($slug) + [
            'version' => $page->published_version,
            'published_at' => Carbon::parse($page->published_at)->toISOString(),
        ] + ($this->decode($page->published_content) ?? []);
    }

    /** @return array<string, mixed> */
    public function inventory(): array
    {
        $pages = DB::table('biophlo.pages')->get(['slug', 'version', 'published_version'])->keyBy('slug');
        $menus = DB::table('biophlo.menus')->get(['key', 'version', 'published_version'])->keyBy('key');

        return [
            'pages' => array_map(fn (ContentPageSlug $slug): array => $this->pageIdentity($slug)
                + $this->versions($pages->get($slug->value)), ContentPageSlug::cases()),
            'menus' => array_map(fn (ContentMenuKey $key): array => ['key' => $key->value]
                + $this->versions($menus->get($key->value)), ContentMenuKey::cases()),
        ];
    }

    /** @return array<string, mixed> */
    public function draftPage(ContentPageSlug $slug): array
    {
        return DB::transaction(function () use ($slug): array {
            $page = $this->page($slug)->sharedLock()->first();
            abort_if($page === null, 404);

            return $this->pageIdentity($slug) + $this->versions($page) + $this->pageContent($page);
        });
    }

    /** @return array<string, mixed> */
    public function draftMenu(ContentMenuKey $key): array
    {
        $menu = $this->menu($key)->first();
        abort_if($menu === null, 404);

        return ['key' => $key->value] + $this->versions($menu) + ($this->decode($menu->draft_content) ?? []);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function savePage(ContentPageSlug $slug, array $input): array
    {
        return DB::transaction(function () use ($slug, $input): array {
            $query = $this->page($slug);
            $query->insertOrIgnore(['slug' => $slug->value]);
            $page = $this->lockVersion($query, (int) $input['version']);
            $page->version++;
            $page->title = $input['title'];
            $page->effective_on = $input['effective_on'] ?? null;
            $query->update(['version' => $page->version, 'title' => $page->title, 'effective_on' => $page->effective_on]);
            DB::table('biophlo.content_blocks')->where('page_slug', $slug->value)->delete();
            $rows = [];
            foreach ($input['blocks'] as $index => $block) {
                $rows[] = [
                    'page_slug' => $slug->value, 'position' => $index + 1, 'type' => $block['type'],
                    'payload' => json_encode($block['payload'], JSON_THROW_ON_ERROR),
                ];
            }
            DB::table('biophlo.content_blocks')->insert($rows);

            return $this->pageIdentity($slug) + $this->versions($page) + $this->pageContent($page);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function saveMenu(ContentMenuKey $key, array $input): array
    {
        return DB::transaction(function () use ($key, $input): array {
            $query = $this->menu($key);
            $query->insertOrIgnore(['key' => $key->value]);
            $menu = $this->lockVersion($query, (int) $input['version']);
            $content = $key === ContentMenuKey::Navigation
                ? ['links' => $input['links']]
                : ['groups' => $input['groups'], 'copyright' => $input['copyright'] ?? null];
            $menu->version++;
            $query->update(['version' => $menu->version, 'draft_content' => json_encode($content, JSON_THROW_ON_ERROR)]);

            return ['key' => $key->value] + $this->versions($menu) + $content;
        });
    }

    /** @return array<string, mixed> */
    public function publishPage(ContentPageSlug $slug, int $version): array
    {
        return $this->pageIdentity($slug) + $this->publish($this->page($slug), $version, $this->pageContent(...));
    }

    /** @return array<string, mixed> */
    public function publishMenu(ContentMenuKey $key, int $version): array
    {
        return ['key' => $key->value] + $this->publish($this->menu($key), $version,
            fn (stdClass $menu): array => $this->decode($menu->draft_content) ?? []);
    }

    /**
     * @param  Closure(stdClass): array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function publish(Builder $query, int $version, Closure $content): array
    {
        return DB::transaction(function () use ($query, $version, $content): array {
            $item = $this->lockVersion($query, $version);
            $draft = $content($item);
            if ($item->published_version !== $version) {
                $query->update([
                    'published_version' => $version,
                    'published_content' => json_encode($draft, JSON_THROW_ON_ERROR),
                    'published_at' => now()->toIso8601String(),
                ]);
                $item->published_version = $version;
            }

            return $this->versions($item) + $draft;
        });
    }

    private function lockVersion(Builder $query, int $version): stdClass
    {
        $item = (clone $query)->lockForUpdate()->first();
        abort_if($item === null, 404);
        abort_unless($item->version === $version, 409, 'This content has changed. Reload it before continuing.');

        return $item;
    }

    /** @return array<string, mixed> */
    private function pageContent(stdClass $page): array
    {
        $blocks = DB::table('biophlo.content_blocks')->where('page_slug', $page->slug)->orderBy('position')->get();

        return [
            'title' => $page->title,
            'effective_on' => $page->effective_on,
            'blocks' => $blocks->map(fn (stdClass $block): array => [
                'type' => $block->type, 'payload' => $this->decode($block->payload),
            ])->all(),
        ];
    }

    /** @return array{slug: string, kind: string, locale: string} */
    private function pageIdentity(ContentPageSlug $slug): array
    {
        return ['slug' => $slug->value, 'kind' => $slug->kind(), 'locale' => 'en'];
    }

    /** @return array{version: int, published_version: int|null} */
    private function versions(?stdClass $item): array
    {
        return ['version' => $item->version ?? 0, 'published_version' => $item->published_version ?? null];
    }

    /** @return array<string, mixed>|null */
    private function decode(?string $content): ?array
    {
        return $content === null ? null : json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    }

    private function page(ContentPageSlug $slug): Builder
    {
        return DB::table('biophlo.pages')->where('slug', $slug->value);
    }

    private function menu(ContentMenuKey $key): Builder
    {
        return DB::table('biophlo.menus')->where('key', $key->value);
    }
}
