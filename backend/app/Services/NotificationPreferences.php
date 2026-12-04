<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class NotificationPreferences
{
    public const DEFAULTS = [
        'course_updates' => true,
        'answers_and_messages' => true,
        'weekly_digest' => false,
    ];

    /** @return array<string, bool> */
    public function get(string $recipientId): array
    {
        $preferences = DB::table('biophlo.notification_preferences')->where('recipient_id', $recipientId)
            ->first(array_keys(self::DEFAULTS));

        return $preferences === null ? self::DEFAULTS : (array) $preferences;
    }

    /** @param array<string, bool> $updates */
    public function update(string $recipientId, array $updates): void
    {
        if ($updates !== []) {
            DB::table('biophlo.notification_preferences')->upsert([
                'recipient_id' => $recipientId,
                ...$updates,
            ], ['recipient_id'], array_keys($updates));
        }
    }
}
