<?php

namespace App\Http\Requests;

use App\Enums\NotificationEvent;
use Illuminate\Foundation\Http\FormRequest;

final class NotificationTemplateRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');
        $text = $create ? ['required'] : ['sometimes', 'required'];
        $keys = array_column(NotificationEvent::cases(), 'value');

        return [
            'event_key' => $create ? ['required', 'in:'.implode(',', $keys)] : ['missing'],
            'channel' => $create ? ['required', 'in:in_app'] : ['missing'],
            'locale' => $create ? ['required', 'string', 'max:35', 'regex:/\A[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*\z/'] : ['missing'],
            'title_template' => [...$text, 'string', 'max:240', 'not_regex:/[<>\x00-\x1F\x7F]/'],
            'body_template' => [...$text, 'string', 'max:4000', 'not_regex:/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'],
            'enabled' => ['sometimes', 'required', 'boolean'],
            'version' => $create ? ['missing'] : ['required', 'integer', 'min:1'],
            'placeholders' => ['missing'],
            'id' => ['missing'],
        ];
    }
}
