<?php

namespace App\Models;

use App\Enums\NotificationEvent;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property NotificationEvent $event_key
 * @property string $channel
 * @property string $locale
 * @property string $title_template
 * @property string $body_template
 * @property bool $enabled
 * @property int $version
 */
final class NotificationTemplate extends Model
{
    use HasUuids;

    protected $table = 'biophlo.notification_templates';

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = ['event_key', 'channel', 'locale', 'title_template', 'body_template', 'enabled'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['event_key' => NotificationEvent::class, 'enabled' => 'boolean', 'version' => 'integer'];
    }
}
