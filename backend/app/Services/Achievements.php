<?php

namespace App\Services;

use App\Contracts\ManualBadgeAwarder;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class Achievements implements ManualBadgeAwarder
{
    public function __construct(private readonly LearningAccess $learning, private readonly AccessPolicy $access, private readonly SecurityAudit $audit) {}

    public function awards(): Builder
    {
        return DB::table('biophlo.badge_awards');
    }

    public function award(Authenticatable $actor, string $badgeId, string $learnerId, string $reason, string $clientRequestId): string
    {
        abort_unless($actor instanceof User && $this->access->allows($actor, 'award-badges'), 403);

        return DB::transaction(function () use ($actor, $badgeId, $learnerId, $reason, $clientRequestId): string {
            $this->lockLearner($learnerId);
            $prior = $this->awards()->where(['awarded_by' => $actor->id, 'request_id' => $clientRequestId])->first();
            if ($prior !== null) {
                abort_unless($prior->badge_id === $badgeId && $prior->learner_id === $learnerId && $prior->reason === $reason, 409);

                return $prior->id;
            }
            abort_unless($this->access->eligible($learnerId, 'learner'), 422);
            $badge = DB::table('biophlo.badge_definitions')->where('id', $badgeId)->where('active', true)->sharedLock()->firstOrFail();
            abort_unless($badge->criterion_type === 'manual', 409, 'This badge is awarded from verified course progress.');

            return $this->store($badge, $learnerId, null, $actor->id, $clientRequestId, $reason);
        }, 3);
    }

    public function evaluate(string $learnerId, string $course, string $release, ?float $percent, ?float $score): void
    {
        if ($percent === null) {
            return;
        }
        $badges = DB::table('biophlo.badge_definitions')->where([
            'active' => true, 'course_id' => $course, 'criterion_type' => 'course_completion',
        ])->where('min_completion_percent', '<=', $percent)->orderBy('id')->get();
        foreach ($badges as $badge) {
            if ($badge->min_final_score_percent === null || ($score !== null && $score >= (int) $badge->min_final_score_percent)) {
                $this->store($badge, $learnerId, $release, null, null, null);
            }
        }
    }

    public function revoke(User $actor, string $id, string $reason): void
    {
        DB::transaction(function () use ($actor, $id, $reason): void {
            $award = $this->awards()->where('id', $id)->firstOrFail(['learner_id']);
            $this->lockLearner($award->learner_id);
            if ($this->awards()->where('id', $id)->whereNull('revoked_at')->update(['revoked_at' => now()->utc()]) === 1) {
                $this->audit->write('badge.revoked', $actor->id, $id, ['reason' => $reason]);
            }
        }, 3);
    }

    public function countBadges(string $learner): int
    {
        return $this->awards()->where('learner_id', $learner)->whereNull('revoked_at')->distinct()->count('badge_id');
    }

    public function redeem(User $learner, string $ruleId, string $requestId): stdClass
    {
        return DB::transaction(function () use ($learner, $ruleId, $requestId): stdClass {
            $this->lockLearner($learner->id);
            $jobs = DB::table('biophlo.reward_redemptions');
            $prior = (clone $jobs)->where(['learner_id' => $learner->id, 'request_id' => $requestId])->first();
            if ($prior !== null) {
                abort_unless($prior->rule_id === $ruleId, 409);

                return $prior;
            }
            $rule = DB::table('biophlo.reward_rules')->where('id', $ruleId)->where('active', true)->sharedLock()->firstOrFail();
            $times = (clone $jobs)->where(['learner_id' => $learner->id, 'rule_id' => $ruleId])->count();
            abort_if(! $rule->repeatable && $times > 0, 409, 'This reward has already been redeemed.');
            $threshold = (int) $rule->required_badges * ($times + 1);
            abort_unless($this->countBadges($learner->id) >= $threshold, 409, 'Earn more badges to unlock this reward.');
            $id = (string) Str::uuid7();
            $grantId = null;
            if ($rule->reward_kind === 'free_course') {
                $grantId = $this->learning->grant($learner, $learner->id, $rule->target_id, $id, now(), null, 'badge_reward', 'reward')->id;
            } else {
                DB::table('biophlo.resources')->where('id', $rule->target_id)->where('status', 'published')->sharedLock()->firstOrFail(['id']);
            }
            $jobs->insert([
                'id' => $id, 'learner_id' => $learner->id, 'rule_id' => $ruleId, 'request_id' => $requestId,
                'sequence' => $times + 1, 'badge_threshold' => $threshold, 'grant_id' => $grantId, 'kind' => $rule->reward_kind, 'target_id' => $rule->target_id,
            ]);
            $this->audit->write('reward.redeemed', $learner->id, $id, ['rule_id' => $ruleId, 'kind' => $rule->reward_kind]);

            return $jobs->where('id', $id)->firstOrFail();
        }, 3);
    }

    private function store(stdClass $badge, string $learnerId, ?string $release, ?string $actor, ?string $requestId, ?string $reason): string
    {
        $id = (string) Str::uuid7();
        $key = ['badge_id' => $badge->id, 'learner_id' => $learnerId, 'definition_revision' => $badge->revision];
        $result = $this->awards()->insertOrIgnore($key + [
            'id' => $id, 'course_version_id' => $release, 'awarded_by' => $actor, 'request_id' => $requestId, 'reason' => $reason,
            'name' => $badge->name, 'description' => $badge->description, 'image_media_id' => $badge->image_media_id,
        ]);
        if ($result === 1) {
            $this->audit->write('badge.awarded', $actor, $id, ['badge_id' => $badge->id, 'learner_id' => $learnerId]);

            return $id;
        }

        return $this->awards()->where($key)->firstOrFail(['id'])->id;
    }

    private function lockLearner(string $id): void
    {
        DB::select('SELECT pg_advisory_xact_lock(772190, hashtext(?))', [$id]);
    }
}
