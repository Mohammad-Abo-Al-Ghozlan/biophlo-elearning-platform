<?php

namespace App\Services;

use App\Enums\NotificationEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class DiscussionNotices
{
    public function __construct(
        private readonly CommunicationPolicy $policy,
        private readonly NotificationPublisher $notifications,
    ) {}

    public function processOne(): bool
    {
        return DB::transaction(function (): bool {
            $table = DB::table('biophlo.discussion_notices');
            $notice = (clone $table)->whereNull('processed_at')->orderBy('post_id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($notice === null) {
                return false;
            }
            $target = User::query()->find($notice->recipient_id);
            $post = DB::table('biophlo.discussion_posts')->where('id', $notice->post_id)->whereNull('removed_at')->first();
            $thread = $post === null ? null : DB::table('biophlo.discussion_threads')->where('id', $post->thread_id)->where('state', 'open')->first();
            if ($target !== null && $thread !== null) {
                if ($notice->event === 'message' && $this->policy->direct($target, $thread)) {
                    $this->notifications->publish($target->id, NotificationEvent::Message, ['sender_name' => 'Course participant'], actionUrl: '/student/messages');
                } elseif ($notice->event === 'answer' && $this->policy->learner($target, $thread->course_id)) {
                    $title = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $thread->title));
                    $this->notifications->publish($target->id, NotificationEvent::Answer, [
                        'author_name' => 'Course participant', 'question_title' => $title === '' ? 'Your question' : mb_substr($title, 0, 160),
                    ], actionUrl: '/student/qa');
                }
            }
            $table->where('post_id', $notice->post_id)->update(['processed_at' => now()->utc()]);

            return true;
        });
    }
}
