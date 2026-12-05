<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AnnouncementPublication
{
    public function __construct(private readonly AnnouncementAudience $audience) {}

    public function transition(User $actor, string $id, string $action, ?Carbon $at, ?int $version): Announcement
    {
        return DB::transaction(function () use ($actor, $id, $action, $at, $version): Announcement {
            $announcement = $this->audience->managedBy($actor)->lockForUpdate()->findOrFail($id);
            if (($action === 'publish' && $announcement->status === 'published')
                || ($action === 'cancel' && $announcement->status === 'draft')
                || ($action === 'schedule' && $at !== null && $announcement->status === 'scheduled' && $announcement->publish_at?->equalTo($at))) {
                return $announcement;
            }
            abort_if($version !== null && $announcement->version !== $version, 409, 'The announcement has changed.');

            if ($action === 'cancel') {
                abort_unless($announcement->status === 'scheduled', 409, 'Only scheduled announcements can be cancelled.');

                return $this->changeState($announcement, 'draft');
            }

            $now = now();
            if ($action === 'schedule' && ($at === null || $at->lessThanOrEqualTo($now))) {
                throw ValidationException::withMessages(['publish_at' => 'Select a future publication time.']);
            }
            $allowed = $action === 'publish' ? ['draft', 'scheduled'] : ['draft'];
            abort_unless(in_array($announcement->status, $allowed, true), 409, 'That publication transition is not allowed.');
            $publicationTime = $at ?? $now;
            if ($announcement->expires_at?->lessThanOrEqualTo($publicationTime)) {
                throw ValidationException::withMessages(['expires_at' => 'Expiry must follow publication.']);
            }
            if (! $this->audience->hasTargets($announcement)) {
                throw ValidationException::withMessages(['audience_type' => 'Assign at least one available cohort to this audience.']);
            }

            return $action === 'schedule'
                ? $this->changeState($announcement, 'scheduled', $at, $actor->id)
                : $this->changeState($announcement, 'published', $now);
        });
    }

    /** @return array{published: int, returned_to_draft: int} */
    public function publishDue(): array
    {
        $ids = Announcement::query()->where('status', 'scheduled')->where('publish_at', '<=', now()->toIso8601String())
            ->orderBy('publish_at')->orderBy('id')->limit(100)->pluck('id');
        $counts = ['published' => 0, 'returned_to_draft' => 0];
        foreach ($ids as $id) {
            $result = DB::transaction(function () use ($id): ?string {
                $announcement = Announcement::query()->lockForUpdate()->find($id);
                $now = now();
                if ($announcement === null || $announcement->status !== 'scheduled' || $announcement->publish_at?->greaterThan($now) !== false) {
                    return null;
                }

                $actor = User::query()->find($announcement->scheduled_by);
                if ($actor !== null && $this->audience->canManage($actor, $announcement->course_id)
                    && ! $announcement->expires_at?->lessThanOrEqualTo($now) && $this->audience->hasTargets($announcement)) {
                    $this->changeState($announcement, 'published', $now);

                    return 'published';
                }
                $this->changeState($announcement, 'draft');

                return 'returned_to_draft';
            });
            if ($result !== null) {
                $counts[$result]++;
            }
        }

        return $counts;
    }

    private function changeState(Announcement $announcement, string $status, ?Carbon $at = null, ?string $scheduler = null): Announcement
    {
        $announcement->forceFill([
            'status' => $status, 'version' => $announcement->version + 1,
            'publish_at' => $status === 'scheduled' ? $at : null,
            'scheduled_by' => $scheduler,
            'published_at' => $status === 'published' ? $at : null,
        ])->save();

        return $announcement->refresh();
    }
}
