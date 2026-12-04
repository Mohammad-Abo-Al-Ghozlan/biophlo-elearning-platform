<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $cohort_id
 * @property string $learner_id
 * @property Carbon $joined_at
 */
final class CohortMember extends Model
{
    protected $table = 'biophlo.cohort_members';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['joined_at' => 'datetime'];
    }
}
