<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $title
 * @property string $type
 * @property int|null $duration_seconds
 * @property bool $preview_enabled
 * @property int $position
 */
final class CourseLesson extends Model
{
    use HasUuids;

    public const TYPES = ['video', 'article', 'quiz', 'assignment'];

    protected $table = 'biophlo.course_lessons';

    protected $fillable = ['title', 'type', 'duration_seconds', 'preview_enabled'];

    protected $attributes = ['preview_enabled' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['duration_seconds' => 'integer', 'preview_enabled' => 'boolean'];
    }
}
