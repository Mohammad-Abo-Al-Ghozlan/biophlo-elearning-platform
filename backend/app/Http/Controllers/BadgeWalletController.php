<?php

namespace App\Http\Controllers;

use App\Http\PlatformResponses as Api;
use App\Services\Achievements;
use App\Services\MediaVault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class BadgeWalletController
{
    public function __construct(private readonly Achievements $badges) {}

    public function wallet(Request $request, ?string $id = null): JsonResponse
    {
        $query = $this->badges->awards()->where('learner_id', Api::actor($request)->id)->select(
            'id', 'badge_id', 'name', 'description', 'image_media_id', 'earned_at', 'revoked_at',
        );
        $record = fn (stdClass $row): array => (array) $row + ['image_url' => route('learner.badge.artwork', ['id' => $row->id], absolute: false)];
        if ($id !== null) {
            return Api::data($record($query->where('id', $id)->firstOrFail()));
        }

        return Api::page($query->orderByDesc('earned_at')->orderByDesc('id'), $request, $record);
    }

    public function artwork(Request $request, string $id, MediaVault $vault): StreamedResponse
    {
        $award = $this->badges->awards()->where('id', $id)->where('learner_id', Api::actor($request)->id)->firstOrFail(['image_media_id']);
        $image = $vault->record($award->image_media_id);
        abort_unless($image !== null && $image->purpose === 'badge_artwork' && $image->visibility === 'private', 404);

        return Storage::disk('biophlo-private')->response($image->object_key, $image->filename, ['Content-Type' => $image->mime_type]);
    }

    public function records(Request $request): JsonResponse
    {
        $filters = $request->validate(['learner_id' => 'sometimes|uuid', 'badge_id' => 'sometimes|uuid']);

        return Api::page($this->badges->awards()->where($filters)->orderByDesc('earned_at')->orderByDesc('id'), $request);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['reason' => 'required|in:incorrect_award,policy_violation,duplicate,learner_request']);
        $this->badges->revoke(Api::actor($request), $id, $data['reason']);

        return Api::data(['id' => $id, 'revoked' => true]);
    }

    public function rewards(Request $request): JsonResponse
    {
        $learner = Api::actor($request);
        $count = $this->badges->countBadges($learner->id);
        $query = DB::table('biophlo.reward_rules as r')->where('r.active', true)->orderBy('r.required_badges')->orderBy('r.id')
            ->select('r.id', 'r.name', 'r.description', 'r.required_badges', 'r.reward_kind', 'r.repeatable')
            ->selectSub(DB::table('biophlo.reward_redemptions')->where('learner_id', $learner->id)->whereColumn('rule_id', 'r.id')->selectRaw('count(*)'), 'redemption_count');

        return Api::page($query, $request, function (stdClass $rule) use ($count): array {
            $times = (int) $rule->redemption_count;
            $threshold = (int) $rule->required_badges * ($rule->repeatable ? $times + 1 : 1);

            return (array) $rule + ['badge_count' => $count, 'next_threshold' => $threshold, 'eligible' => ($times === 0 || $rule->repeatable) && $count >= $threshold];
        });
    }

    public function redeem(Request $request, string $id): JsonResponse
    {
        $input = Api::input($request, ['request_id' => 'required|uuid']);

        return Api::data($this->badges->redeem(Api::actor($request), $id, $input['request_id']), 201);
    }

    public function redemptions(Request $request): JsonResponse
    {
        return Api::page(DB::table('biophlo.reward_redemptions')->where('learner_id', Api::actor($request)->id)
            ->orderByDesc('redeemed_at')->orderByDesc('id'), $request);
    }

    public function downloadReward(Request $request, string $id, MediaVault $vault): StreamedResponse
    {
        $record = DB::table('biophlo.reward_redemptions as rr')->where(['rr.id' => $id, 'rr.learner_id' => Api::actor($request)->id, 'rr.kind' => 'bonus_resource'])
            ->join('biophlo.resources as r', 'r.id', '=', 'rr.target_id')->where('r.status', 'published')->firstOrFail(['r.asset_media_id']);
        $asset = $record->asset_media_id === null ? null : $vault->pdf($record->asset_media_id);
        abort_if($asset === null, 404);

        return $vault->downloadFile($asset);
    }
}
