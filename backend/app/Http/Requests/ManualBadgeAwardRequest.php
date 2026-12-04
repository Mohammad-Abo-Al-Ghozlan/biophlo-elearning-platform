<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ManualBadgeAwardRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'badge_id' => ['required', 'uuid'],
            'learner_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:500', 'not_regex:/\x00/'],
            'client_request_id' => ['required', 'uuid'],
        ];
    }
}
