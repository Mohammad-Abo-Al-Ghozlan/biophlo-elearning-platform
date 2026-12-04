<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $course_id
 * @property string $title
 * @property string|null $description
 * @property int $position
 */
final class CourseModule extends Model
{
    use HasUuids;

    protected $table = 'biophlo.course_modules';

    protected $fillable = ['title', 'description'];

    /** @return HasMany<CourseLesson, $this> */
    public function lessons(): HasMany
    {
        return $this->hasMany(CourseLesson::class, 'module_id')->orderBy('position');
    }
}
