<?php

namespace App\Services;

use App\Enums\NotificationEvent;
use App\Enums\SecurityNotice;
use App\Models\InboxNotification;
use App\Models\NotificationTemplate;
use Illuminate\Support\Facades\Validator;

final class NotificationPublisher
{
    public function __construct(private readonly NotificationPreferences $preferences) {}

    /**
     * Publish after the source event has committed and its recipient has been authorized.
     *
     * @param  array<string, string>  $payload
     */
    public function publish(string $recipientId, NotificationEvent $event, array $payload, string $locale = 'en', ?string $actionUrl = null): ?InboxNotification
    {
        $recipientId = strtolower($recipientId);
        $locale = strtolower($locale);
        $rules = [
            'recipient_id' => ['required', 'uuid'],
            'locale' => ['required', 'regex:/\A[a-z]{2,8}(?:-[a-z0-9]{1,8})*\z/', 'max:35'],
            'action_url' => ['nullable', 'max:512', 'regex:/\A\/[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*\/?\z/'],
            'payload' => ['required', 'array:'.implode(',', $event->placeholders())],
        ];
        foreach ($event->placeholders() as $key) {
            $rules['payload.'.$key] = ['required', 'string', 'max:160', 'not_regex:/[<>\x00-\x1F\x7F]/'];
        }
        Validator::make([
            'recipient_id' => $recipientId, 'locale' => $locale, 'action_url' => $actionUrl, 'payload' => $payload,
        ], $rules)->validate();

        $preference = $event->preference();
        if ($preference !== null && ! $this->preferences->get($recipientId)[$preference]) {
            return null;
        }

        $templates = NotificationTemplate::query()->where('event_key', $event->value)->where('channel', 'in_app')
            ->whereIn('locale', [$locale, 'en'])->get()->keyBy('locale');
        $template = $templates->get($locale) ?? $templates->get('en');
        if ($template === null || ! $template->enabled) {
            return null;
        }

        return InboxNotification::query()->create([
            'recipient_id' => $recipientId,
            'event_key' => $event->value,
            'title' => mb_substr(NotificationTemplateText::render($template->title_template, $payload), 0, 240),
            'detail' => mb_substr(NotificationTemplateText::render($template->body_template, $payload), 0, 4000),
            'action_url' => $actionUrl,
        ])->refresh();
    }

    public function publishSecurityNotice(string $recipientId, SecurityNotice $notice): InboxNotification
    {
        Validator::make(['recipient_id' => $recipientId], ['recipient_id' => ['required', 'uuid']])->validate();

        return InboxNotification::query()->create([
            'recipient_id' => strtolower($recipientId),
            'event_key' => InboxNotification::SECURITY_EVENT,
            'title' => $notice->value,
            'detail' => 'Review your account activity in your security settings.',
            'action_url' => '/student/security',
        ])->refresh();
    }
}
