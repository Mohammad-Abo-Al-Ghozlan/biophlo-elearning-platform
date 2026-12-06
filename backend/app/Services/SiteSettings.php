<?php

namespace App\Services;

use App\Enums\ContentPageSlug;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SiteSettings
{
    private const BRAND_KEYS = ['site_name', 'logo_media_id', 'favicon_media_id', 'social_media_id', 'contact_email', 'contact_phone', 'canonical_url', 'meta_title', 'meta_description'];

    private const GENERAL = ['timezone' => 'Asia/Beirut', 'maintenance_message' => null, 'maintenance' => false, 'enabled_locales' => ['en', 'ar']];

    public function __construct(private readonly MediaVault $vault, private readonly SecurityAudit $audit) {}

    /** @return array<string, mixed> */
    public function read(string $section): array
    {
        $value = DB::table('biophlo.site_settings')->where('section', $section)->value('settings');
        $known = $section === 'brand' ? array_fill_keys(self::BRAND_KEYS, null) : self::GENERAL;

        return array_intersect_key(is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : [], $known) + $known;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function update(User $actor, string $section, array $fields): array
    {
        return DB::transaction(function () use ($actor, $section, $fields): array {
            $query = DB::table('biophlo.site_settings')->where('section', $section);
            $query->lockForUpdate()->firstOrFail();
            foreach (['logo_media_id', 'favicon_media_id', 'social_media_id'] as $key) {
                if (isset($fields[$key]) && ! $this->vault->canAttachCover($actor, $fields[$key])) {
                    throw ValidationException::withMessages([$key => 'Select an approved public image.']);
                }
            }
            $next = $fields + $this->read($section);
            $query->update(['settings' => json_encode($next, JSON_THROW_ON_ERROR)]);
            $this->audit->write('site.settings_updated', $actor->id, null, ['section' => $section]);

            return $next;
        });
    }

    public function validKey(string $key): bool
    {
        if (in_array($key, ['site.site_name', 'site.meta_title', 'site.meta_description'], true)) {
            return true;
        }
        if (preg_match('/\Apage\.([a-z0-9_-]+)\.title\z/', $key, $matches)) {
            return ContentPageSlug::tryFrom($matches[1]) !== null;
        }

        return false;
    }

    public function locale(string $requested): string
    {
        return in_array($requested, $this->read('general')['enabled_locales'], true) ? $requested : 'en';
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public function translations(string $locale, array $keys): array
    {
        if ($locale === 'en') {
            return [];
        }

        return DB::table('biophlo.content_translations')->where('locale', $locale)
            ->where('approved', true)->whereIn('key', $keys)->pluck('text', 'key')->all();
    }
}
