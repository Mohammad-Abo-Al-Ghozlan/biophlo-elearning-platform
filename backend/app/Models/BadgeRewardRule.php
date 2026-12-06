<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property string|null $description
 * @property int $required_badges
 * @property string $reward_kind
 * @property string $target_id
 * @property bool $active
 * @property bool $repeatable
 * @property Carbon|null $retired_at
 */
final class BadgeRewardRule extends Model
{
    use HasUuids;

    public const RESOURCE_REWARD = 'bonus_resource';

    public const COURSE_REWARD = 'free_course';

    protected $table = 'biophlo.reward_rules';

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = ['name', 'description', 'required_badges', 'reward_kind', 'target_id', 'active', 'repeatable'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'required_badges' => 'integer',
            'active' => 'boolean',
            'repeatable' => 'boolean',
            'retired_at' => 'datetime',
        ];
    }
}
