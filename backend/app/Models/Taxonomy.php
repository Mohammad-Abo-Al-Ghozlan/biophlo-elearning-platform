<?php

namespace App\Models;

use App\Enums\TaxonomyType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property TaxonomyType $type
 * @property string $name
 * @property string $slug
 * @property int $sort_order
 * @property bool $is_active
 */
final class Taxonomy extends Model
{
    use HasUuids;

    protected $table = 'biophlo.taxonomies';

    protected $fillable = ['name', 'slug', 'sort_order', 'is_active'];

    protected $attributes = [
        'sort_order' => 0,
        'is_active' => true,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => TaxonomyType::class,
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
