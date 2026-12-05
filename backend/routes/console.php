<?php

use App\Services\AnnouncementPublication;
use App\Services\CoursePublication;
use App\Services\FoundationFixtureSeeder;
use App\Services\MediaVault;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('fixtures:seed-foundation', function (FoundationFixtureSeeder $seeder): void {
    try {
        $seeder->seed();
    } catch (LogicException $error) {
        $this->fail($error->getMessage());
    }

    $this->info('Foundation fixtures are ready.');
})->purpose('Seed synthetic foundation fixtures into a local development or test database');

Artisan::command('identity:bootstrap-owner {id} {--confirm}', function (): void {
    $id = $this->argument('id');
    if (! $this->option('confirm') || ! is_string($id) || ! Str::isUuid($id)) {
        $this->fail('Supply a verified account UUID and --confirm.');
    }
    $db = DB::connection('pgsql_migrations');
    $bootstrapped = $db->transaction(function () use ($db, $id): bool {
        $role = $db->table('biophlo.roles')->where('key', 'owner')->lockForUpdate()->first(['id']);
        if ($role === null || $db->table('biophlo.user_roles')->where('role_id', $role->id)->exists()) {
            return false;
        }
        $user = $db->table('biophlo.users')->where('id', $id)->where('status', 'active')
            ->whereNotNull('email_verified_at')->lockForUpdate()->first(['id']);
        if ($user === null) {
            return false;
        }
        $db->table('biophlo.user_roles')->insert(['user_id' => $id, 'role_id' => $role->id]);
        $db->table('biophlo.sessions')->where('user_id', $id)->delete();
        $db->table('biophlo.active_sessions')->where('user_id', $id)->delete();
        $db->table('biophlo.session_history')->insert(['id' => (string) Str::uuid7(), 'user_id' => $id, 'event' => 'roles_changed']);

        return true;
    });
    if (! $bootstrapped) {
        $this->fail('An owner already exists or the requested identity is not eligible.');
    }
    $this->info('Owner bootstrapped. Sign in again and enroll MFA.');
});

Artisan::command('courses:publish-due', function (CoursePublication $publication): void {
    $counts = $publication->publishDue();
    $this->info(sprintf('Published: %d; returned to review: %d.', $counts['published'], $counts['returned_to_review']));
});

Schedule::command('courses:publish-due')->everyMinute()->withoutOverlapping(5);

Artisan::command('announcements:publish-due', function (AnnouncementPublication $publication): void {
    $counts = $publication->publishDue();
    $this->info(sprintf('Published: %d; returned to draft: %d.', $counts['published'], $counts['returned_to_draft']));
});

Schedule::command('announcements:publish-due')->everyMinute()->withoutOverlapping(5);

Artisan::command('media:rescan {id}', function (MediaVault $vault): void {
    $id = $this->argument('id');
    if (! is_string($id) || ! Str::isUuid($id)) {
        $this->fail('Provide a media UUID.');
    }
    $this->info($vault->rescan($id) ?? 'No quarantined asset for this ID.');
});
