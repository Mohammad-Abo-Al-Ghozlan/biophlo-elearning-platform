<?php

namespace App\Http\Requests;

use App\Enums\ContentMenuKey;
use App\Enums\ContentPageSlug;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ContentDraftRequest extends FormRequest
{
    private const SHORT_TEXT = 'regex:/\A[^<>\x00-\x1F\x7F]+\z/u';

    private const BODY_TEXT = 'regex:/\A[^<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+\z/u';

    private const PATH = 'regex:~\A/(?:[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*)*/?)?(?:\#[a-z][a-z0-9-]*)?\z~';

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $slug = $this->route('slug');
        $rules = $slug instanceof ContentPageSlug ? $this->pageRules($slug) : $this->menuRules();

        return ['version' => ['required', 'integer', 'min:0', 'max:2147483646']] + $rules;
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $slug = $this->route('slug');
            $allowed = match (true) {
                $slug instanceof ContentPageSlug && $slug->kind() === 'legal' => ['version', 'title', 'effective_on', 'blocks'],
                $slug instanceof ContentPageSlug => ['version', 'title', 'blocks'],
                $this->route('menuKey') === ContentMenuKey::Navigation => ['version', 'links'],
                default => ['version', 'groups', 'copyright'],
            };
            foreach (array_diff(array_keys($this->all()), $allowed) as $field) {
                $validator->errors()->add((string) $field, 'This field is not part of this content type.');
            }
        }];
    }

    /** @return array<string, list<string>> */
    private function pageRules(ContentPageSlug $slug): array
    {
        $rules = [
            'title' => ['required', 'string', 'max:160', self::SHORT_TEXT],
            'blocks' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'blocks.*' => ['required', 'array:type,payload'],
        ];
        if ($slug->kind() === 'legal') {
            $rules['effective_on'] = ['required', 'date_format:Y-m-d', 'regex:/\A[1-9]\d{3}-\d{2}-\d{2}\z/'];
        }

        $blocks = $this->input('blocks');
        if (! is_array($blocks) || ! array_is_list($blocks) || count($blocks) > 30) {
            return $rules;
        }

        foreach (array_keys($blocks) as $index) {
            $key = "blocks.{$index}";
            $type = $slug->blockType($index);
            $rules["{$key}.type"] = ['required', 'in:'.$type];
            $rules += $this->blockRules("{$key}.payload", $type);
        }

        return $rules;
    }

    /** @return array<string, list<string>> */
    private function blockRules(string $key, string $type): array
    {
        $heading = ['required', 'string', 'max:160', self::SHORT_TEXT];
        $body = ['required', 'string', 'max:12000', self::BODY_TEXT];

        return match ($type) {
            'hero' => [
                $key => ['required', 'array:heading,summary,cta'],
                "{$key}.heading" => $heading,
                "{$key}.summary" => ['required', 'string', 'max:500', self::BODY_TEXT],
                "{$key}.cta" => ['sometimes', 'required', 'array:label,target_path', 'required_array_keys:label,target_path'],
                "{$key}.cta.label" => ['required_with:'.$key.'.cta', 'string', 'max:80', self::SHORT_TEXT],
                "{$key}.cta.target_path" => ['required_with:'.$key.'.cta', 'string', 'max:240', self::PATH],
            ],
            'profile' => [
                $key => ['required', 'array:name,role,bio'],
                "{$key}.name" => $heading,
                "{$key}.role" => ['required', 'string', 'max:120', self::SHORT_TEXT],
                "{$key}.bio" => $body,
            ],
            default => [
                $key => ['required', 'array:heading,body'],
                "{$key}.heading" => $heading,
                "{$key}.body" => $body,
            ],
        };
    }

    /** @return array<string, list<string>> */
    private function menuRules(): array
    {
        if ($this->route('menuKey') === ContentMenuKey::Navigation) {
            return $this->linkRules('links');
        }

        return [
            'copyright' => ['sometimes', 'nullable', 'string', 'max:240', self::SHORT_TEXT],
            'groups' => ['required', 'array', 'list', 'min:1', 'max:8'],
            'groups.*' => ['required', 'array:heading,links'],
            'groups.*.heading' => ['required', 'string', 'max:80', self::SHORT_TEXT],
        ] + $this->linkRules('groups.*.links');
    }

    /** @return array<string, list<string>> */
    private function linkRules(string $key): array
    {
        return [
            $key => ['required', 'array', 'list', 'min:1', 'max:20'],
            "{$key}.*" => ['required', 'array:label,target_path'],
            "{$key}.*.label" => ['required', 'string', 'max:80', self::SHORT_TEXT],
            "{$key}.*.target_path" => ['required', 'string', 'max:240', self::PATH],
        ];
    }
}
