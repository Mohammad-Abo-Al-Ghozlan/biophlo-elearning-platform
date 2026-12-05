<?php

namespace App\Models;

use App\Enums\TaxonomyType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $status
 * @property string|null $instructor_id
 * @property string|null $cover_media_id
 * @property string|null $short_description
 * @property Carbon|null $enrollment_opens_at
 * @property Carbon|null $enrollment_closes_at
 * @property int $outline_version
 * @property string|null $current_version_id
 * @property string|null $scheduled_by
 * @property Carbon|null $scheduled_publish_at
 */
final class Course extends Model
{
    use HasUuids;

    public const TAXONOMY_TYPES = [
        'subject_id' => TaxonomyType::Subjects,
        'category_id' => TaxonomyType::Categories,
        'curriculum_id' => TaxonomyType::Curricula,
        'exam_board_id' => TaxonomyType::ExamBoards,
        'grade_id' => TaxonomyType::Grades,
        'level_id' => TaxonomyType::Levels,
    ];

    protected $table = 'biophlo.courses';

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = [
        'slug', 'title', 'subtitle', 'short_description', 'description', 'locale', 'instructor_id', 'cover_media_id',
        'objectives', 'requirements', 'estimated_study_minutes', 'assessment_strategy', 'visibility',
        'enrollment_opens_at', 'enrollment_closes_at', 'seat_limit', 'meta_title', 'meta_description', 'canonical_url',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'outline_version' => 'integer',
            'objectives' => 'array',
            'requirements' => 'array',
            'estimated_study_minutes' => 'integer',
            'enrollment_opens_at' => 'datetime',
            'enrollment_closes_at' => 'datetime',
            'scheduled_publish_at' => 'datetime',
            'seat_limit' => 'integer',
        ];
    }

    /** @return BelongsToMany<Taxonomy, $this> */
    public function taxonomies(): BelongsToMany
    {
        return $this->belongsToMany(Taxonomy::class, 'biophlo.course_taxonomies', 'course_id', 'taxonomy_id');
    }

    /** @return HasMany<CourseModule, $this> */
    public function modules(): HasMany
    {
        return $this->hasMany(CourseModule::class)->orderBy('position');
    }
}
