<?php

namespace App\Http\Resources;

use App\Enums\NotificationEvent;
use App\Models\InboxNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin InboxNotification */
final class NotificationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $essential = $this->event_key === InboxNotification::SECURITY_EVENT;

        return [
            'id' => $this->id,
            'event_key' => $this->event_key,
            'kind' => $essential ? 'security' : NotificationEvent::from($this->event_key)->kind(),
            'essential' => $essential,
            'title' => $this->title,
            'detail' => $this->detail,
            'created_at' => $this->created_at->toISOString(),
            'read_at' => $this->read_at?->toISOString(),
            'action_url' => $this->action_url,
        ];
    }
}
