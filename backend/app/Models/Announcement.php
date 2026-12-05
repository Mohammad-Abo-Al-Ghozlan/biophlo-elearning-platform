<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $title
 * @property string|null $excerpt
 * @property string $body
 * @property string $category
 * @property bool $is_important
 * @property string $audience_type
 * @property string|null $course_id
 * @property string $status
 * @property int $version
 * @property string|null $scheduled_by
 * @property Carbon|null $publish_at
 * @property Carbon|null $published_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $read_at
 */
final class Announcement extends Model
{
    use HasUuids;

    public const CATEGORIES = ['course_update', 'live_session', 'community', 'platform'];

    protected $table = 'biophlo.announcements';

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $attributes = ['status' => 'draft', 'version' => 1, 'is_important' => false];

    protected $fillable = ['title', 'excerpt', 'body', 'category', 'is_important', 'audience_type', 'course_id', 'expires_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_important' => 'boolean', 'version' => 'integer', 'publish_at' => 'datetime',
            'published_at' => 'datetime', 'expires_at' => 'datetime', 'read_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return BelongsToMany<Cohort, $this> */
    public function cohorts(): BelongsToMany
    {
        return $this->belongsToMany(Cohort::class, 'biophlo.announcement_cohorts')->orderBy('biophlo.cohorts.id');
    }
}
