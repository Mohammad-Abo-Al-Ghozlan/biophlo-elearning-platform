<?php

use App\Services\AnnouncementPublication;
use App\Services\BulkOperations;
use App\Services\CoursePublication;
use App\Services\DeploymentChecks;
use App\Services\DiscussionNotices;
use App\Services\ExportJobs;
use App\Services\FoundationFixtureSeeder;
use App\Services\MailOutbox;
use App\Services\MediaVault;
use App\Services\ProviderSandbox;
use App\Services\Runtime\PackageImports;
use App\Services\Runtime\RuntimeProgress;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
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

Artisan::command('learning:work', function (PackageImports $imports, RuntimeProgress $progress): void {
    if (! Config::boolean('learning.runtime.enabled')) {
        return;
    }
    for ($i = 0; $i < 10 && $progress->reconcileOne(); $i++) {
        // Drain due results before importing another archive.
    }
    $imports->processOne();
})->purpose('Process private SCORM imports and reconcile provider results');

Schedule::command('learning:work')->everyMinute()->withoutOverlapping(5);

Artisan::command('communication:notify', function (DiscussionNotices $notices): void {
    for ($i = 0; $i < 30 && $notices->processOne(); $i++) {
        // Notifications and queue acknowledgements commit together.
    }
});

Schedule::command('communication:notify')->everyMinute()->withoutOverlapping(5);

Artisan::command('mail:deliver-outbox', function (MailOutbox $outbox): void {
    for ($i = 0; $i < 15 && $outbox->workOne(); $i++) {
        // Bound each scheduler pass. Pending records remain durable across restarts.
    }
});

Schedule::command('mail:deliver-outbox')->everyMinute()->withoutOverlapping(5);

Artisan::command('data:work', function (ExportJobs $exports, BulkOperations $bulk): void {
    $exports->cleanup();
    for ($i = 0; $i < 5 && $exports->processOne(); $i++) {
        // Export processing is bounded per pass.
    }
    $bulk->processOne();
});

Schedule::command('data:work')->everyMinute()->withoutOverlapping(10);

Artisan::command('ops:heartbeat', function (DeploymentChecks $checks): void {
    $checks->beat();
})->purpose('Record that the scheduler is ticking; does not imply that all jobs succeeded');

Schedule::command('ops:heartbeat')->everyMinute();

Artisan::command('ops:preflight {--migration}', function (DeploymentChecks $checks): int {
    try {
        $result = $checks->preflight((bool) $this->option('migration'));
    } catch (Throwable) {
        $this->error('The preflight could not confirm the database and schema boundaries.');

        return 1;
    }
    foreach ($result as $check => $passed) {
        $this->line(sprintf('%s %s', $passed ? 'PASS' : 'FAIL', $check));
    }

    return in_array(false, $result, true) ? 1 : 0;
})->purpose('Check the configured database role and TLS without modifying data');

Artisan::command('sandbox:mail-queue {--confirm-sandbox}', function (ProviderSandbox $sandbox): int {
    if (! $this->option('confirm-sandbox')) {
        $this->error('Confirm that this is the approved sandbox and that the Resend test recipients may be used.');

        return 2;
    }
    try {
        $ids = $sandbox->queueMail();
    } catch (LogicException $error) {
        $this->error($error->getMessage());

        return 2;
    }
    $this->line('delivered outbox UUID: '.$ids['delivered']);
    $this->line('bounced outbox UUID: '.$ids['bounced']);

    return 0;
})->purpose('Queue synthetic mail only to Resend’s fixed test recipients');

Artisan::command('sandbox:mail-check {delivered} {bounced}', function (ProviderSandbox $sandbox): int {
    $passed = true;
    foreach (['delivered', 'bounced'] as $type) {
        try {
            $id = $this->argument($type);
            $ok = is_string($id) && $sandbox->mailObserved($id, $type);
        } catch (LogicException $error) {
            $this->error($error->getMessage());

            return 2;
        }
        $passed = $passed && $ok;
        $this->line(($ok ? 'PASS ' : 'PENDING ').$type.' signed delivery event');
    }

    return $passed ? 0 : 1;
})->purpose('Verify the sandbox signed delivery and bounce were persisted');

Artisan::command('sandbox:scorm-check {attempt} {--completion=} {--success=} {--score=} {--require-postback} {--confirm-sandbox}', function (ProviderSandbox $sandbox): int {
    $attempt = $this->argument('attempt');
    if (! $this->option('confirm-sandbox') || ! is_string($attempt)) {
        $this->error('Confirm the approved local provider sandbox before fetching an attempt.');

        return 2;
    }
    try {
        $result = $sandbox->scormObserved($attempt);
    } catch (LogicException $error) {
        $this->error($error->getMessage());

        return 2;
    } catch (Throwable) {
        $this->error('Could not verify the sandbox registration against the pinned package.');

        return 1;
    }
    $passed = true;
    foreach (['completion', 'success', 'score'] as $key) {
        $expected = $this->option($key);
        if (! is_string($expected)) {
            continue;
        }
        $observed = $expected === 'not-reported' ? $result[$key] === null :
            ($key === 'score' ? is_numeric($expected) && $result[$key] === (float) $expected : $result[$key] === $expected);
        $passed = $passed && $observed;
    }
    if ($this->option('require-postback')) {
        $passed = $passed && $result['authenticated_events'] > 0;
    }
    $this->line(json_encode($result, JSON_THROW_ON_ERROR));

    return $passed ? 0 : 1;
})->purpose('Check a synthetic SCORM attempt without printing credentials or launch links');

Artisan::command('media:rescan {id}', function (MediaVault $vault): void {
    $id = $this->argument('id');
    if (! is_string($id) || ! Str::isUuid($id)) {
        $this->fail('Provide a media UUID.');
    }
    $this->info($vault->rescan($id) ?? 'No quarantined asset for this ID.');
});
