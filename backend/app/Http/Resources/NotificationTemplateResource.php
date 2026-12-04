<?php

namespace App\Http\Resources;

use App\Models\NotificationTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin NotificationTemplate */
final class NotificationTemplateResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_key' => $this->event_key->value,
            'channel' => $this->channel,
            'locale' => $this->locale,
            'title_template' => $this->title_template,
            'body_template' => $this->body_template,
            'placeholders' => $this->event_key->placeholders(),
            'enabled' => $this->enabled,
            'version' => $this->version,
        ];
    }
}
