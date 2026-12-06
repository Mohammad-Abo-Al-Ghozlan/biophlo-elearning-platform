<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

final class AnalyticsEvents
{
    public function acquisition(string $learnerId): void
    {
        $day = now()->utc()->toDateString();
        $key = hash_hmac('sha256', 'visit:'.$day.':'.$learnerId, Config::string('app.key'));
        DB::table('biophlo.analytics_events')->insertOrIgnore(['event_key' => $key, 'type' => 'acquisition', 'day' => $day]);
    }

    public function learning(string $type, string $enrollment, string $course, Carbon $at): void
    {
        $day = $at->utc()->toDateString();
        $key = $type.':'.$enrollment.($type === 'engagement' ? ':'.$day : '');
        DB::table('biophlo.analytics_events')->insertOrIgnore([
            'event_key' => $key, 'type' => $type, 'course_id' => $course, 'enrollment_id' => $enrollment, 'day' => $day,
        ]);
    }
}
