<?php

namespace App\Http\Controllers;

use App\Enums\NotificationEvent;
use App\Http\Middleware\RequireNotificationAccess;
use App\Http\Resources\NotificationResource;
use App\Models\InboxNotification;
use App\Services\NotificationPreferences;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class InboxNotificationController
{
    public function __construct(private readonly NotificationPreferences $preferences) {}

    public function index(Request $request): JsonResponse
    {
        $visible = $this->visible($request);
        $filters = Validator::make($request->query(), [
            'kind' => ['sometimes', 'required', 'in:course,answer,achievement,digest,security'],
            'unread' => ['sometimes', 'required', 'in:true,false,1,0'],
            'page' => ['sometimes', 'required', 'integer', 'between:1,10000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ])->validate();

        $unreadCount = (clone $visible)->whereNull('read_at')->count();
        if (isset($filters['kind'])) {
            $events = $filters['kind'] === 'security'
                ? [InboxNotification::SECURITY_EVENT]
                : array_column(array_filter(NotificationEvent::cases(), fn (NotificationEvent $event): bool => $event->kind() === $filters['kind']), 'value');
            $visible->whereIn('event_key', $events);
        }
        if (isset($filters['unread'])) {
            if (filter_var($filters['unread'], FILTER_VALIDATE_BOOLEAN)) {
                $visible->whereNull('read_at');
            } else {
                $visible->whereNotNull('read_at');
            }
        }

        $page = $visible->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(perPage: (int) ($filters['per_page'] ?? 50), page: (int) ($filters['page'] ?? 1));

        return response()->json([
            'data' => NotificationResource::collection($page->getCollection()),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'unread_count' => $unreadCount,
            ],
        ]);
    }

    public function update(Request $request, string $id): NotificationResource
    {
        $visible = $this->visible($request);
        $request->validate(['read' => ['required', 'boolean']]);
        $notification = DB::transaction(function () use ($request, $visible, $id): InboxNotification {
            $notification = $visible->lockForUpdate()->findOrFail($id);
            $notification->read_at = $request->boolean('read')
                ? ($notification->read_at ?? $notification->freshTimestamp())
                : null;
            $notification->save();

            return $notification;
        });

        return new NotificationResource($notification);
    }

    public function readAll(Request $request): Response
    {
        $this->visible($request)->whereNull('read_at')->update(['read_at' => DB::raw('CURRENT_TIMESTAMP')]);

        return response()->noContent();
    }

    public function dismiss(Request $request, string $id): Response
    {
        $visible = $this->visible($request);
        DB::transaction(function () use ($id, $visible): void {
            $notification = $visible->lockForUpdate()->findOrFail($id);
            abort_if($notification->event_key === InboxNotification::SECURITY_EVENT, 409, 'Security notices are retained in the inbox.');
            $notification->dismissed_at = $notification->freshTimestamp();
            $notification->save();
        });

        return response()->noContent();
    }

    public function preferences(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->preferences->get(RequireNotificationAccess::recipientId($request))]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $recipientId = RequireNotificationAccess::recipientId($request);
        $keys = array_keys(NotificationPreferences::DEFAULTS);
        $rules = ['preferences' => ['present', 'array:'.implode(',', $keys)]];
        foreach ($keys as $key) {
            $rules['preferences.'.$key] = ['sometimes', 'required', 'boolean'];
        }
        $data = Validator::make(['preferences' => $request->all()], $rules)->validate();
        $this->preferences->update($recipientId, array_map(fn (mixed $value): bool => (bool) $value, $data['preferences']));

        return response()->json(['data' => $this->preferences->get($recipientId)]);
    }

    /** @return Builder<InboxNotification> */
    private function visible(Request $request): Builder
    {
        return InboxNotification::query()->where('recipient_id', RequireNotificationAccess::recipientId($request))
            ->whereNull('dismissed_at');
    }
}
