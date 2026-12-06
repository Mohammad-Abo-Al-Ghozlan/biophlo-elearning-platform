<?php

namespace App\Http\Controllers;

use App\Http\PlatformResponses as Api;
use App\Models\User;
use App\Services\AccessPolicy;
use App\Services\CommunicationPolicy;
use App\Services\LearningAccess;
use App\Services\MediaVault;
use App\Services\SecurityAudit;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CommunicationsController
{
    private const MODERATION = 'required|in:reported_abuse,safeguarding,policy_review';

    private const BODY = ['required', 'string', 'max:6000', 'not_regex:/[<>\x00]/'];

    public function __construct(
        private readonly CommunicationPolicy $policy,
        private readonly AccessPolicy $access,
        private readonly LearningAccess $learning,
        private readonly SecurityAudit $audit,
        private readonly MediaVault $vault,
    ) {}

    public function index(Request $request, string $channel): JsonResponse
    {
        $actor = Api::actor($request);
        $kind = $this->kind($channel);
        $query = $this->threads($kind)->select('id', 'course_id', 'title', 'state', 'created_at', 'updated_at');
        if ($kind === 'qa') {
            $filter = $request->validate(['course_id' => 'required|uuid', 'q' => 'sometimes|string|max:120']);
            abort_unless($this->policy->course($actor, $filter['course_id']), 403);
            $query->where('course_id', $filter['course_id'])->where('state', 'open');
            if (isset($filter['q'])) {
                $query->whereRaw('strpos(lower(title), lower(?)) > 0', [$filter['q']]);
            }
        } elseif ($kind === 'direct') {
            $query->where(fn (Builder $q) => $q->where('learner_id', $actor->id)->orWhere('assignee_id', $actor->id))
                ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('biophlo.course_instructors as ci')
                    ->join('biophlo.users as u', 'u.id', '=', 'ci.instructor_id')
                    ->whereColumn('ci.course_id', 'discussion_threads.course_id')->whereColumn('ci.instructor_id', 'discussion_threads.assignee_id')
                    ->where('u.status', 'active')->whereNotNull('u.email_verified_at')
                    ->whereExists(fn (Builder $roles) => $roles->selectRaw('1')->from('biophlo.user_roles as ur')
                        ->join('biophlo.roles as r', 'r.id', '=', 'ur.role_id')->whereColumn('ur.user_id', 'u.id')->where('r.key', 'instructor')))
                ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('biophlo.enrollments as e')
                    ->join('biophlo.courses as c', 'c.id', '=', 'e.course_id')->join('biophlo.users as learner', 'learner.id', '=', 'e.learner_id')
                    ->where('c.status', 'published')->whereNotNull('c.current_version_id')
                    ->where('learner.status', 'active')->whereNotNull('learner.email_verified_at')
                    ->whereColumn('e.learner_id', 'discussion_threads.learner_id')->whereColumn('e.course_id', 'discussion_threads.course_id')
                    ->whereIn('e.id', $this->learning->currentGrants()->select('enrollment_id')))
                ->selectSub(DB::table('biophlo.discussion_reads')->whereColumn('thread_id', 'discussion_threads.id')->where('user_id', $actor->id)->select('read_through_at'), 'read_through_at');
        } else {
            $query->where('learner_id', $actor->id);
        }

        return Api::page($query->orderByDesc('updated_at')->orderByDesc('id'), $request);
    }

    public function create(Request $request, string $channel): JsonResponse
    {
        $actor = Api::actor($request);
        $kind = $this->kind($channel);
        if ($kind === 'direct') {
            $data = Api::input($request, ['course_id' => 'required|uuid']);
            abort_unless($this->policy->learner($actor, $data['course_id']), 403);
            $candidate = DB::table('biophlo.course_instructors as ci')->join('biophlo.users as u', 'u.id', '=', 'ci.instructor_id')
                ->where('ci.course_id', $data['course_id'])->where('u.status', 'active')->whereNotNull('u.email_verified_at')
                ->join('biophlo.user_roles as ur', 'ur.user_id', '=', 'u.id')->join('biophlo.roles as r', 'r.id', '=', 'ur.role_id')
                ->where('r.key', 'instructor')->orderBy('ci.instructor_id')->value('ci.instructor_id');
            abort_unless(is_string($candidate) && $candidate !== $actor->id, 409, 'No instructor is available for this course.');
            $key = ['course_id' => $data['course_id'], 'learner_id' => $actor->id, 'assignee_id' => $candidate, 'kind' => $kind];
            $this->threads($kind)->insertOrIgnore($key + ['id' => (string) Str::uuid7(), 'title' => 'Course instructor']);

            return Api::data($this->summary($this->threads($kind)->where($key)->firstOrFail()), 201);
        }
        $rules = ['title' => ['required', 'string', 'max:180', 'not_regex:/[<>\x00]/'], 'body' => self::BODY, 'request_id' => 'required|uuid'];
        if ($kind === 'qa') {
            $rules['course_id'] = 'required|uuid';
        } else {
            $rules['attachment_id'] = 'sometimes|nullable|uuid';
        }
        $data = Api::input($request, $rules);
        if ($kind === 'qa') {
            abort_unless($this->policy->learner($actor, $data['course_id']), 403);
            $this->blockContactDetails($data['title']);
            $this->blockContactDetails($data['body']);
        }
        $thread = DB::transaction(function () use ($actor, $data, $kind): stdClass {
            DB::select('SELECT pg_advisory_xact_lock(772191, hashtext(?))', [$actor->id.'|'.$data['request_id']]);
            $prior = $this->threads($kind)->join('biophlo.discussion_posts as p', 'p.thread_id', '=', 'discussion_threads.id')
                ->where('discussion_threads.learner_id', $actor->id)->where('p.author_id', $actor->id)->where('p.request_id', $data['request_id'])
                ->first(['discussion_threads.*', 'p.body', 'p.attachment_id']);
            if ($prior !== null) {
                abort_unless($prior->title === $data['title'] && $prior->course_id === ($data['course_id'] ?? null)
                    && $prior->body === $data['body'] && $prior->attachment_id === ($data['attachment_id'] ?? null), 409);

                return $prior;
            }
            $id = (string) Str::uuid7();
            $this->threads($kind)->insert([
                'id' => $id, 'kind' => $kind, 'learner_id' => $actor->id, 'course_id' => $data['course_id'] ?? null, 'title' => $data['title'],
            ]);
            $thread = $this->threads($kind)->where('id', $id)->firstOrFail();
            $this->append($actor, $thread, $data['request_id'], $data['body'], $data['attachment_id'] ?? null, notify: false);

            return $thread;
        }, 3);

        return Api::data($this->summary($thread), 201);
    }

    public function posts(Request $request, string $channel, string $id): JsonResponse
    {
        $actor = Api::actor($request);
        $kind = $this->kind($channel);
        if ($request->isMethod('POST')) {
            $rules = ['body' => self::BODY, 'request_id' => 'required|uuid'];
            if ($kind === 'ticket') {
                $rules['attachment_id'] = 'sometimes|nullable|uuid';
            }
            $data = Api::input($request, $rules);
            if ($kind !== 'ticket') {
                $this->blockContactDetails($data['body']);
            }
            $post = DB::transaction(function () use ($actor, $id, $kind, $data): stdClass {
                $thread = $this->thread($actor, $kind, $id, lock: true);
                abort_unless($thread->state === 'open', 409);

                return $this->append($actor, $thread, $data['request_id'], $data['body'], $data['attachment_id'] ?? null);
            }, 3);

            return Api::data($this->postRecord($actor, $post), 201);
        }
        $thread = $this->thread($actor, $kind, $id);

        return Api::page($this->postQuery($thread->id), $request, fn (stdClass $post): array => $this->postRecord($actor, $post));
    }

    public function editQuestion(Request $request, string $id, string $postId): JsonResponse
    {
        $actor = Api::actor($request);
        $data = Api::input($request, ['body' => self::BODY]);
        $this->blockContactDetails($data['body']);
        $updated = DB::transaction(function () use ($actor, $id, $postId, $data): int {
            $this->thread($actor, 'qa', $id, lock: true);

            return $this->postQuery($id)->where(['id' => $postId, 'author_id' => $actor->id])->update(['body' => $data['body'], 'edited_at' => now()->utc()]);
        });
        abort_unless($updated === 1, 404);

        return Api::data(['id' => $postId, 'edited' => true]);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $actor = Api::actor($request);
        $data = Api::input($request, ['post_id' => 'required|uuid']);
        DB::transaction(function () use ($actor, $id, $data): void {
            $this->thread($actor, 'direct', $id, lock: true);
            $post = $this->postQuery($id)->where('id', $data['post_id'])->firstOrFail(['created_at']);
            $table = DB::table('biophlo.discussion_reads');
            $key = ['thread_id' => $id, 'user_id' => $actor->id];
            $table->insertOrIgnore($key + ['read_through_at' => $post->created_at]);
            $table->where($key)->where('read_through_at', '<', $post->created_at)->update(['read_through_at' => $post->created_at]);
        });

        return Api::data(['id' => $id, 'read' => true]);
    }

    public function moderate(Request $request, string $channel, string $id): JsonResponse
    {
        $actor = Api::actor($request);
        $kind = $this->kind($channel);
        $data = Api::input($request, [
            'reason' => self::MODERATION, 'operation' => 'required|in:review,archive,reopen,remove_post', 'post_id' => 'required_if:operation,remove_post|uuid',
        ]);
        DB::transaction(function () use ($actor, $id, $kind, $data): void {
            $query = $this->threads($kind)->where('id', $id);
            $query->lockForUpdate()->firstOrFail(['id']);
            if ($data['operation'] === 'remove_post') {
                $this->postQuery($id)->where('id', $data['post_id'])->firstOrFail(['id']);
                $this->postQuery($id)->where('id', $data['post_id'])->update(['removed_at' => now()->utc()]);
            } elseif ($data['operation'] !== 'review') {
                $query->update(['state' => $data['operation'] === 'archive' ? 'archived' : 'open', 'updated_at' => now()->utc()]);
            }
            $this->audit->write('communication.moderated', $actor->id, $id, ['operation' => $data['operation'], 'reason' => $data['reason'], 'post_id' => $data['post_id'] ?? null]);
        });
        if ($data['operation'] !== 'review') {
            return Api::data(['id' => $id, 'operation' => $data['operation']]);
        }

        return Api::page($this->postQuery($id), $request, fn (stdClass $post): array => $this->postRecord($actor, $post));
    }

    public function adminTickets(Request $request, ?string $id = null): JsonResponse
    {
        $actor = Api::actor($request);
        $query = $this->threads('ticket');
        if ($id === null) {
            $filters = $request->validate(['state' => 'sometimes|in:open,closed', 'assignee_id' => 'sometimes|uuid']);
            if (! $this->access->hasRole($actor, 'owner')) {
                $query->where(fn (Builder $q) => $q->whereNull('assignee_id')->orWhere('assignee_id', $actor->id));
            }

            return Api::page($query->where($filters)->select('id', 'state', 'assignee_id', 'created_at', 'updated_at')
                ->orderByDesc('updated_at')->orderByDesc('id'), $request);
        }
        if ($request->isMethod('get')) {
            $item = $this->thread($actor, 'ticket', $id);

            return Api::data($this->summary($item) + ['assignee_id' => $item->assignee_id]);
        }
        $data = Api::input($request, ['assignee_id' => 'sometimes|required|uuid', 'state' => 'sometimes|required|in:open,closed']);
        $updated = DB::transaction(function () use ($actor, $query, $id, $data): stdClass {
            $query->where('id', $id);
            $item = (clone $query)->lockForUpdate()->firstOrFail();
            $owner = $this->access->hasRole($actor, 'owner');
            if (! $owner) {
                abort_unless($item->assignee_id === $actor->id || ($item->assignee_id === null && ($data['assignee_id'] ?? null) === $actor->id), 403);
                abort_if(isset($data['assignee_id']) && $data['assignee_id'] !== $actor->id, 403);
            }
            if (isset($data['assignee_id'])) {
                $assignee = User::query()->find($data['assignee_id']);
                abort_unless($assignee !== null && $this->access->allows($assignee, 'manage-support'), 422);
            }
            $query->update($data + ['updated_at' => now()->utc()]);
            $this->audit->write('support.ticket_updated', $actor->id, $id, [
                'state' => $data['state'] ?? $item->state, 'assignee_id' => $data['assignee_id'] ?? $item->assignee_id,
            ]);

            return $query->firstOrFail();
        });

        return Api::data($this->summary($updated) + ['assignee_id' => $updated->assignee_id]);
    }

    public function ticketFile(Request $request, string $id, string $postId): StreamedResponse
    {
        $this->thread(Api::actor($request), 'ticket', $id);
        $post = $this->postQuery($id)->where('id', $postId)->firstOrFail(['attachment_id']);
        $asset = $post->attachment_id === null ? null : $this->vault->record($post->attachment_id);
        abort_unless($asset !== null && $asset->purpose === 'support_document', 404);

        return $this->vault->downloadFile($asset);
    }

    private function threads(string $kind): Builder
    {
        return DB::table('biophlo.discussion_threads')->where('discussion_threads.kind', $kind);
    }

    private function kind(string $channel): string
    {
        return match ($channel) {
            'questions' => 'qa',
            'conversations' => 'direct',
            'tickets' => 'ticket',
            default => abort(404),
        };
    }

    private function thread(User $actor, string $kind, string $id, bool $lock = false): stdClass
    {
        $query = $this->threads($kind)->where('id', $id);
        $thread = ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
        $allowed = match ($kind) {
            'qa' => $thread->state === 'open' && $this->policy->course($actor, $thread->course_id),
            'direct' => $this->policy->direct($actor, $thread),
            default => $this->policy->support($actor, $thread),
        };
        abort_unless($allowed, 404);

        return $thread;
    }

    private function postQuery(string $thread): Builder
    {
        return DB::table('biophlo.discussion_posts')->where('thread_id', $thread)->whereNull('removed_at')->orderBy('created_at')->orderBy('id');
    }

    private function append(User $actor, stdClass $thread, string $requestId, string $body, ?string $attachment, bool $notify = true): stdClass
    {
        $query = DB::table('biophlo.discussion_posts');
        $key = ['thread_id' => $thread->id, 'author_id' => $actor->id, 'request_id' => $requestId];
        $previous = (clone $query)->where($key)->first();
        if ($previous !== null) {
            abort_unless($previous->body === $body && $previous->attachment_id === $attachment, 409);

            return $previous;
        }
        if ($attachment !== null) {
            $file = $this->vault->record($attachment, lock: true);
            abort_unless($thread->kind === 'ticket' && $file !== null && $file->purpose === 'support_document'
                && $file->owner_id === $actor->id && $file->mime_type === 'application/pdf', 422, 'Select a scanned PDF you uploaded for support.');
        }
        $id = (string) Str::uuid7();
        $query->insert($key + ['id' => $id, 'body' => $body, 'attachment_id' => $attachment]);
        $this->threads($thread->kind)->where('id', $thread->id)->update(['updated_at' => now()->utc()]);
        $recipient = $actor->id === $thread->learner_id ? $thread->assignee_id : $thread->learner_id;
        if ($notify && $thread->kind !== 'ticket' && is_string($recipient)) {
            DB::table('biophlo.discussion_notices')->insert(['post_id' => $id, 'recipient_id' => $recipient, 'event' => $thread->kind === 'qa' ? 'answer' : 'message']);
        }

        return $query->where('id', $id)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function summary(stdClass $thread): array
    {
        return array_intersect_key((array) $thread, array_flip(['id', 'course_id', 'title', 'state', 'created_at', 'updated_at']));
    }

    /** @return array<string, mixed> */
    private function postRecord(User $actor, stdClass $post): array
    {
        return [
            'id' => $post->id, 'body' => $post->removed_at === null ? $post->body : null, 'is_mine' => $post->author_id === $actor->id,
            'created_at' => $post->created_at, 'edited_at' => $post->edited_at,
            'attachment_url' => $post->attachment_id === null || $post->removed_at !== null ? null
                : route('support.attachment', ['id' => $post->thread_id, 'postId' => $post->id], absolute: false),
        ];
    }

    private function blockContactDetails(string $text): void
    {
        if (preg_match('~@|https?://|(?:[0-9][ .()+-]*){7,}|[0-9]{3}[-.][0-9]{3}~iu', $text)) {
            throw ValidationException::withMessages(['body' => 'Do not share personal contact details or external links.']);
        }
    }
}
