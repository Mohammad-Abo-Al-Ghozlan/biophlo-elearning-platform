<?php

namespace App\Http\Controllers;

use App\Http\Resources\AnnouncementResource;
use App\Http\Resources\PaginatedResource;
use App\Models\Announcement;
use App\Models\User;
use App\Services\AnnouncementAudience;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class LearnerAnnouncementController
{
    private const TABLE = 'biophlo.announcements';

    private const READS = 'biophlo.announcement_reads';

    public function __construct(private readonly AnnouncementAudience $audience) {}

    public function index(Request $request): JsonResponse
    {
        $learner = $this->learner($request);
        $query = $this->withReadStatus($this->audience->visibleTo($learner), $learner);
        $filter = Validator::make($request->query(), [
            'category' => ['sometimes', 'required', 'in:'.implode(',', Announcement::CATEGORIES)],
        ])->validate();
        if (isset($filter['category'])) {
            $query->where('category', $filter['category']);
        }

        return PaginatedResource::response($query->orderByDesc('published_at')->orderByDesc(self::TABLE.'.id'), $request, AnnouncementResource::class);
    }

    public function update(Request $request, string $id): AnnouncementResource
    {
        $learner = $this->learner($request);
        $visible = $this->audience->visibleTo($learner)->whereKey($id);
        $request->validate(['read' => ['required', 'boolean']]);
        $announcement = DB::transaction(function () use ($request, $visible, $learner): Announcement {
            if ($request->boolean('read')) {
                $this->markRead(clone $visible, $learner);
            } else {
                DB::table(self::READS)->where('learner_id', $learner->id)
                    ->whereIn('announcement_id', (clone $visible)->select(self::TABLE.'.id')->toBase())->delete();
            }

            return $this->withReadStatus($visible, $learner)->firstOrFail();
        });

        return new AnnouncementResource($announcement);
    }

    public function readAll(Request $request): Response
    {
        $learner = $this->learner($request);
        $this->markRead($this->audience->visibleTo($learner), $learner);

        return response()->noContent();
    }

    /**
     * @param  Builder<Announcement>  $query
     * @return Builder<Announcement>
     */
    private function withReadStatus(Builder $query, User $learner): Builder
    {
        return $query->leftJoin(self::READS.' as receipt', function (JoinClause $join) use ($learner): void {
            $join->on('receipt.announcement_id', '=', self::TABLE.'.id')->where('receipt.learner_id', $learner->id);
        })->select(self::TABLE.'.*', 'receipt.read_at')->with('author:id,name');
    }

    /** @param Builder<Announcement> $query */
    private function markRead(Builder $query, User $learner): void
    {
        $rows = $query->select(self::TABLE.'.id')
            ->selectRaw('CAST(? AS uuid), CAST(? AS timestamptz)', [$learner->id, now()->toIso8601String()]);
        DB::table(self::READS)->insertOrIgnoreUsing(['announcement_id', 'learner_id', 'read_at'], $rows->toBase());
    }

    private function learner(Request $request): User
    {
        $learner = $request->user('web');
        abort_unless($learner instanceof User, 401);

        return $learner;
    }
}
