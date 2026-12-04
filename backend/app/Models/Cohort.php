<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property string|null $description
 * @property string $status
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class Cohort extends Model
{
    use HasUuids;

    public const STATUSES = ['draft', 'active', 'archived'];

    protected $table = 'biophlo.cohorts';

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = ['name', 'description', 'status', 'starts_at', 'ends_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    /** @return HasMany<CohortMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(CohortMember::class);
    }
}
