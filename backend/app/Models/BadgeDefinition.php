<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property string|null $description
 * @property string $course_id
 * @property string $image_media_id
 * @property string $criterion_type
 * @property int|null $min_completion_percent
 * @property int|null $min_final_score_percent
 * @property bool $active
 * @property Carbon|null $retired_at
 */
final class BadgeDefinition extends Model
{
    use HasUuids;

    public const CRITERION_TYPES = ['manual', 'course_completion'];

    protected $table = 'biophlo.badge_definitions';

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = [
        'name', 'description', 'course_id', 'image_media_id', 'active', 'criterion_type',
        'min_completion_percent', 'min_final_score_percent',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'min_completion_percent' => 'integer',
            'min_final_score_percent' => 'integer',
            'retired_at' => 'datetime',
        ];
    }
}
