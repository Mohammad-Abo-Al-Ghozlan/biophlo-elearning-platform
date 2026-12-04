<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $event_key
 * @property string $title
 * @property string $detail
 * @property string|null $action_url
 * @property Carbon|null $read_at
 * @property Carbon|null $dismissed_at
 * @property Carbon $created_at
 */
final class InboxNotification extends Model
{
    use HasUuids;

    public const SECURITY_EVENT = 'security_alert';

    protected $table = 'biophlo.notifications';

    protected $dateFormat = 'Y-m-d H:i:sP';

    public $timestamps = false;

    protected $fillable = ['recipient_id', 'event_key', 'title', 'detail', 'action_url'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'dismissed_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
