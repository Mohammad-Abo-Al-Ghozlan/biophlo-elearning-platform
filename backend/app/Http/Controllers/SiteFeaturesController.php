<?php

namespace App\Http\Controllers;

use App\Http\PlatformResponses as Api;
use App\Services\SecurityAudit;
use App\Services\SiteSettings;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class SiteFeaturesController
{
    private const PLAIN = 'not_regex:/[<>\x00]/';

    public function __construct(private readonly SiteSettings $settings, private readonly SecurityAudit $audit) {}

    public function settings(Request $request, string $section): JsonResponse
    {
        $key = $section === 'site' ? 'brand' : 'general';
        if (! $request->isMethod('PATCH')) {
            return Api::data($this->settings->read($key));
        }
        $rules = $key === 'brand' ? [
            'site_name' => ['sometimes', 'nullable', 'string', 'max:100', self::PLAIN],
            'logo_media_id' => 'sometimes|nullable|uuid',
            'favicon_media_id' => 'sometimes|nullable|uuid',
            'social_media_id' => 'sometimes|nullable|uuid',
            'contact_email' => 'sometimes|nullable|email:rfc|max:254',
            'contact_phone' => 'sometimes|nullable|regex:/\A\+[0-9]{7,15}\z/',
            'canonical_url' => 'sometimes|nullable|url:https|max:512',
            'meta_title' => ['sometimes', 'nullable', 'string', 'max:160', self::PLAIN],
            'meta_description' => ['sometimes', 'nullable', 'string', 'max:320', self::PLAIN],
        ] : [
            'timezone' => 'sometimes|required|timezone',
            'maintenance_message' => ['sometimes', 'nullable', 'string', 'max:240', self::PLAIN],
            'maintenance' => 'sometimes|required|boolean:strict',
            'enabled_locales' => 'sometimes|required|array|list|min:1|max:2',
        ];
        $data = Api::input($request, $rules);
        if (isset($data['canonical_url'])) {
            $parts = parse_url($data['canonical_url']);
            if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || preg_match('/[\\\\\x00-\x20]/', $data['canonical_url'])) {
                throw ValidationException::withMessages(['canonical_url' => 'Use an HTTPS URL without credentials or fragments.']);
            }
        }
        if (isset($data['enabled_locales'])) {
            $request->validate(['enabled_locales.*' => 'required|string|in:en,ar|distinct:strict']);
            if (! in_array('en', $data['enabled_locales'], true)) {
                throw ValidationException::withMessages(['enabled_locales' => 'English is the fallback and must remain enabled.']);
            }
        }

        return Api::data($this->settings->update(Api::actor($request), $key, $data));
    }

    public function maintenance(): JsonResponse
    {
        $settings = $this->settings->read('general');

        return Api::data(['active' => $settings['maintenance'], 'message' => $settings['maintenance'] ? $settings['maintenance_message'] : null]);
    }

    public function translations(Request $request): JsonResponse
    {
        if ($request->isMethod('get')) {
            return Api::page(DB::table('biophlo.content_translations')->orderBy('key')->orderBy('locale'), $request);
        }
        $data = Api::input($request, [
            'key' => 'required|string|max:120', 'locale' => 'required|in:ar',
            'text' => ['required', 'string', 'max:320', self::PLAIN], 'approved' => 'required|boolean:strict',
        ]);
        abort_unless($this->settings->validKey($data['key']), 422, 'Unknown translation key.');
        DB::transaction(function () use ($request, $data): void {
            DB::table('biophlo.content_translations')->upsert($data, ['key', 'locale'], ['text', 'approved']);
            $this->audit->write('site.translation_saved', Api::actor($request)->id, null, ['key' => $data['key'], 'approved' => $data['approved']]);
        });

        return Api::data($data);
    }

    public function publicEntries(Request $request, string $kind): JsonResponse
    {
        $query = $this->entries($kind)->where('state', 'published')->select('id', 'title', 'position', 'kind', 'body');

        return Api::page($query->orderBy('position')->orderBy('id'), $request, $this->entryRecord(...));
    }

    public function adminEntries(Request $request, string $kind, ?string $id = null): JsonResponse
    {
        $query = $this->entries($kind);
        if ($request->isMethod('get')) {
            if ($id !== null) {
                return Api::data($this->entryRecord($query->where('id', $id)->firstOrFail()));
            }
            $data = $request->validate(['state' => 'sometimes|in:draft,published,archived']);

            return Api::page($query->where($data)->orderBy('position')->orderBy('id'), $request, $this->entryRecord(...));
        }
        if ($request->isMethod('delete')) {
            return Api::data($this->state($request, $kind, (string) $id, 'archived'));
        }
        $fields = match ($kind) {
            'videos' => [
                'youtube_id' => 'required|regex:/\A[A-Za-z0-9_-]{11}\z/',
                'description' => ['nullable', 'string', 'max:2000', self::PLAIN],
                'transcript' => ['nullable', 'string', 'max:30000', self::PLAIN],
                'caption_locale' => 'nullable|in:en,ar',
            ],
            'faqs' => [
                'category' => 'required|in:courses,account,accessibility,general,learning',
                'answer' => ['required', 'string', 'max:8000', self::PLAIN],
            ],
            default => [
                'quote' => ['required', 'string', 'max:1500', self::PLAIN],
                'attribution' => ['required', 'string', 'max:120', self::PLAIN],
                'consent_confirmed' => 'accepted',
            ],
        };
        $data = Api::input($request, $fields + ['title' => ['required', 'string', 'max:180', self::PLAIN], 'position' => 'sometimes|integer|between:0,10000']);
        $body = array_intersect_key($data, $fields);
        $result = DB::transaction(function () use ($request, $query, $id, $kind, $data, $body): stdClass {
            $attrs = ['title' => $data['title'], 'position' => $data['position'] ?? 0, 'body' => json_encode($body, JSON_THROW_ON_ERROR), 'updated_at' => now()->utc()];
            if ($id === null) {
                $id = (string) Str::uuid7();
                $query->insert(['id' => $id, 'kind' => $kind] + $attrs);
            } else {
                $record = (clone $query)->where('id', $id)->lockForUpdate()->firstOrFail(['state']);
                abort_unless($record->state === 'draft', 409, 'Return published content to draft before editing.');
                (clone $query)->where('id', $id)->update($attrs);
            }
            $this->audit->write('site.entry_saved', Api::actor($request)->id, $id, ['kind' => $kind]);

            return $query->where('id', $id)->firstOrFail();
        });

        return Api::data($this->entryRecord($result), $id === null ? 201 : 200);
    }

    public function publish(Request $request, string $kind, string $id): JsonResponse
    {
        $data = Api::input($request, ['state' => 'required|in:draft,published,archived']);

        return Api::data($this->state($request, $kind, $id, $data['state']));
    }

    public function inquiry(Request $request): JsonResponse
    {
        $values = Api::input($request, [
            'kind' => 'required|in:contact,waitlist', 'name' => ['required', 'string', 'max:120', self::PLAIN],
            'email' => 'required|email:rfc|max:254',
            'message' => ['required_if:kind,contact', 'nullable', 'string', 'max:4000', self::PLAIN],
            'consent' => 'accepted', 'website' => 'sometimes|nullable|string|max:200',
        ]);
        if (empty($values['website'])) {
            DB::table('biophlo.inquiries')->insert([
                'id' => (string) Str::uuid7(), 'kind' => $values['kind'], 'name' => $values['name'],
                'email' => Str::lower($values['email']), 'message' => $values['message'] ?? null, 'consent_version' => 'contact-v1',
            ]);
        }

        return Api::data(['received' => true], 202);
    }

    public function adminInquiries(Request $request, ?string $id = null): JsonResponse
    {
        $table = DB::table('biophlo.inquiries');
        if ($id === null) {
            $filters = $request->validate(['status' => 'sometimes|in:new,reviewing,closed', 'kind' => 'sometimes|in:contact,waitlist']);

            return Api::page($table->where($filters)->orderByDesc('created_at')->orderByDesc('id'), $request);
        }
        $query = $table->where('id', $id);
        if ($request->isMethod('patch')) {
            $input = Api::input($request, ['status' => 'required|in:new,reviewing,closed']);
            DB::transaction(function () use ($query, $input, $request, $id): void {
                $previous = (clone $query)->lockForUpdate()->firstOrFail(['status', 'closed_at']);
                $query->update(['status' => $input['status'], 'closed_at' => $input['status'] === 'closed' ? ($previous->closed_at ?? now()->utc()) : null]);
                $this->audit->write('site.inquiry_status', Api::actor($request)->id, $id, ['status' => $input['status']]);
            });
        }

        return Api::data($query->firstOrFail());
    }

    public function saved(Request $request, ?string $kind = null, ?string $id = null): JsonResponse
    {
        $actor = Api::actor($request);
        $table = DB::table('biophlo.saved_items as s');
        if ($kind === null || $id === null) {
            $query = $table->where('s.learner_id', $actor->id)->select('s.kind', 's.item_id', 's.saved_at');
            $query->where(function (Builder $group): void {
                foreach (['courses', 'resources', 'past-papers', 'videos'] as $kind) {
                    $group->orWhere(fn (Builder $q) => $q->where('s.kind', $kind)
                        ->whereIn('s.item_id', $this->available($kind)));
                }
            });

            return Api::page($query->orderByDesc('s.saved_at')->orderBy('s.item_id'), $request);
        }
        $key = ['learner_id' => $actor->id, 'kind' => $kind, 'item_id' => $id];
        if ($request->isMethod('delete')) {
            $table->where($key)->delete();
        } else {
            abort_unless($this->available($kind)->where('item.id', $id)->exists(), 404);
            $table->insertOrIgnore($key);
        }

        return Api::data(['kind' => $kind, 'item_id' => $id, 'saved' => ! $request->isMethod('delete')]);
    }

    private function available(string $kind): Builder
    {
        return match ($kind) {
            'courses' => DB::table('biophlo.courses as item')->join('biophlo.course_versions as v', 'v.id', '=', 'item.current_version_id')
                ->where('item.status', 'published')->where('v.snapshot->course->visibility', 'public')->select('item.id'),
            'resources', 'past-papers' => DB::table(($kind === 'resources' ? 'biophlo.resources' : 'biophlo.papers').' as item')
                ->where('item.visibility', 'public')->where('item.status', 'published')->select('item.id'),
            default => DB::table('biophlo.site_entries as item')->where('item.kind', 'videos')->where('item.state', 'published')->select('item.id'),
        };
    }

    private function entries(string $kind): Builder
    {
        return DB::table('biophlo.site_entries')->where('kind', $kind);
    }

    /** @return array<string, mixed> */
    private function state(Request $request, string $kind, string $id, string $state): array
    {
        return DB::transaction(function () use ($request, $kind, $id, $state): array {
            $query = $this->entries($kind)->where('id', $id);
            $record = (clone $query)->lockForUpdate()->firstOrFail();
            abort_if($record->state === 'archived' && $state === 'published', 409, 'Restore the draft before publishing.');
            if ($record->state !== $state) {
                $query->update(['state' => $state, 'updated_at' => now()->utc()]);
                $this->audit->write('site.entry_state', Api::actor($request)->id, $id, ['state' => $state]);
            }

            return $this->entryRecord($query->firstOrFail());
        });
    }

    /** @return array<string, mixed> */
    private function entryRecord(stdClass $entry): array
    {
        $body = json_decode($entry->body, true, flags: JSON_THROW_ON_ERROR);
        unset($body['consent_confirmed']);
        if ($entry->kind === 'videos') {
            $body['embed_url'] = 'https://www.youtube-nocookie.com/embed/'.$body['youtube_id'];
        }
        $data = (array) $entry;
        unset($data['body']);

        return $data + $body;
    }
}
