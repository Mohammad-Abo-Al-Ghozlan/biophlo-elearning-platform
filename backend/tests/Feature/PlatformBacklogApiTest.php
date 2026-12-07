<?php

namespace Tests\Feature;

use App\Contracts\LearningRuntime;
use App\Models\User;
use App\Services\Achievements;
use App\Services\BulkOperations;
use App\Services\DeploymentChecks;
use App\Services\ExportJobs;
use App\Services\MailOutbox;
use App\Services\ProviderSandbox;
use App\Services\Runtime\PackageImports;
use App\Services\Runtime\RuntimeProgress;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as ProviderRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class PlatformBacklogApiTest extends PostgresTestCase
{
    private const API = '/api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        try {
            DB::rollBack(0);
        } finally {
            parent::tearDown();
        }
    }

    public function test_profile_is_self_only_and_directory_is_redacted(): void
    {
        $learner = $this->fixtureUser();
        $other = $this->fixtureUser();
        $admin = $this->fixtureUser('admin');
        $this->actingAs($learner);
        $this->getJson(self::API.'/me/preferences')->assertOk()->assertJsonPath('data.locale', 'en');
        $this->patchJson(self::API.'/me/preferences', ['locale' => 'ar', 'high_contrast' => true])
            ->assertOk()->assertJsonPath('data.locale', 'ar')->assertJsonPath('data.high_contrast', true);
        $this->patchJson(self::API.'/me/profile', ['display_name' => 'Learner one'])->assertOk()->assertJsonPath('data.display_name', 'Learner one');
        $this->patchJson(self::API.'/me/profile', ['email' => 'not-allowed@example.test'])->assertUnprocessable();
        $this->patchJson(self::API.'/me/preferences', ['user_id' => $other->id])->assertUnprocessable();
        $this->getJson(self::API.'/admin/users', ['X-Role' => 'owner'])->assertForbidden();
        $this->actingAs($other);
        $this->getJson(self::API.'/me/preferences')->assertOk()->assertJsonPath('data.locale', 'en');
        $this->actingAs($admin);
        $response = $this->getJson(self::API.'/admin/students?q=Synthetic&per_page=1')->assertOk()
            ->assertJsonPath('meta.per_page', 1)->assertJsonPath('data.0.roles.0', 'learner')->json('data.0');
        $this->assertArrayNotHasKey('password', $response);
        $this->assertArrayNotHasKey('session_id', $response);
        $this->patchJson(self::API.'/admin/users/'.$learner->id.'/status', ['status' => 'suspended', 'reason' => 'security'])->assertForbidden();
        $this->assertDatabaseHas('biophlo.users', ['id' => $learner->id, 'status' => 'active']);
    }

    public function test_brand_translations_and_content_publication_are_allowlisted(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
        $site = self::API.'/admin/settings/site';
        $this->patchJson($site, ['unknown_secret' => 'fixture sample'])->assertUnprocessable();
        $this->patchJson($site, ['canonical_url' => 'http://example.test/'])->assertUnprocessable();
        $this->patchJson($site, ['canonical_url' => 'https://user@example.test/'])->assertUnprocessable();
        $this->patchJson($site, ['logo_media_id' => $this->id()])->assertUnprocessable();
        $this->patchJson($site, ['site_name' => 'Biophlo', 'canonical_url' => 'https://example.test/'])->assertOk();
        $translation = ['key' => 'site.site_name', 'locale' => 'ar', 'text' => 'بيوفلو', 'approved' => false];
        $this->putJson(self::API.'/admin/content-translations', $translation)->assertOk();
        $this->getJson(self::API.'/site?locale=ar')->assertOk()->assertJsonPath('data.brand.site_name', 'Biophlo')
            ->assertJsonPath('data.localization.direction', 'rtl');
        $this->putJson(self::API.'/admin/content-translations', array_replace($translation, ['approved' => true]))->assertOk();
        $this->getJson(self::API.'/site?locale=ar')->assertOk()->assertJsonPath('data.brand.site_name', 'بيوفلو');
        $this->patchJson(self::API.'/admin/settings/general', ['maintenance' => true, 'maintenance_message' => 'A scheduled update'])->assertOk();
        $this->getJson(self::API.'/site/maintenance')->assertOk()->assertJsonPath('data.active', true);
        $video = ['title' => 'Synthetic cell video', 'youtube_id' => 'abc123_XY-z', 'transcript' => 'Cells make up living organisms.', 'caption_locale' => 'en'];
        $this->postJson(self::API.'/admin/videos', array_replace($video, ['youtube_id' => 'https://example.test/']))->assertUnprocessable();
        $id = $this->postJson(self::API.'/admin/videos', $video)->assertCreated()->json('data.id');
        $this->getJson(self::API.'/videos')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(self::API.'/admin/videos/'.$id.'/publish', ['state' => 'published'])->assertOk();
        $this->getJson(self::API.'/videos')->assertOk()->assertJsonPath('data.0.transcript', $video['transcript'])
            ->assertJsonPath('data.0.embed_url', 'https://www.youtube-nocookie.com/embed/'.$video['youtube_id']);

        $learner = $this->fixtureUser();
        $this->actingAs($learner);
        $this->putJson(self::API.'/me/saved/videos/'.$id)->assertOk();
        $this->putJson(self::API.'/me/saved/videos/'.$id)->assertOk();
        $this->getJson(self::API.'/me/saved')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($this->fixtureUser());
        $this->getJson(self::API.'/me/saved')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::API.'/admin/contact-inquiries')->assertForbidden();
    }

    public function test_course_history_remains_after_entitlement_expires_or_is_revoked(): void
    {
        $learner = $this->fixtureUser();
        $other = $this->fixtureUser();
        $admin = $this->fixtureUser('admin');
        [$course] = $this->published($admin, ['seat_limit' => 1]);
        $input = [
            'learner_id' => $learner->id, 'course_id' => $course, 'request_id' => $this->id(),
            'starts_at' => now()->addMinutes(2)->toIso8601String(), 'ends_at' => now()->addMinutes(10)->toIso8601String(), 'reason' => 'staff_approval',
        ];
        $grant = $this->postJson(self::API.'/admin/enrollments', $input)->assertCreated()->json('data.id');
        $this->postJson(self::API.'/admin/enrollments', $input)->assertCreated()->assertJsonPath('data.id', $grant);
        $this->postJson(self::API.'/admin/enrollments', array_replace($input, ['request_id' => $this->id(), 'learner_id' => $other->id]))->assertConflict();
        $this->actingAs($learner);
        $this->getJson(self::API.'/me/courses/'.$course)->assertOk()->assertJsonPath('data.access_active', false);
        $this->getJson(self::API.'/me/courses/'.$course.'/modules')->assertNotFound();
        $this->travel(3)->minutes();
        $this->getJson(self::API.'/me/courses/'.$course.'/modules')->assertOk()->assertJsonPath('data.modules.0.lessons.0.title', 'Fixture lesson');
        $this->actingAs($other);
        $this->getJson(self::API.'/me/courses/'.$course)->assertNotFound();
        $this->actingAs($admin);
        $this->postJson(self::API.'/admin/enrollments/'.$grant.'/revoke', ['reason' => 'correction'])->assertOk();
        $this->actingAs($learner);
        $this->getJson(self::API.'/me/courses/'.$course)->assertOk()->assertJsonPath('data.access_active', false);
        $this->getJson(self::API.'/me/courses/'.$course.'/modules')->assertNotFound();
        $this->assertDatabaseHas('biophlo.security_audit', ['target_id' => $learner->id, 'action' => 'learning.revoked']);
        $this->travelBack();
    }

    public function test_runtime_pins_registration_and_only_uses_authenticated_provider_results(): void
    {
        $admin = $this->fixtureUser('admin');
        $learner = $this->fixtureUser(providerSandbox: true);
        [$course, $release] = $this->published($admin);
        $this->grant($learner, $course);
        $package = $this->id();
        DB::table('biophlo.package_versions')->insert([
            'id' => $package, 'created_by' => $admin->id, 'sha256' => str_repeat('a', 64), 'standard' => 'scorm_2004',
            'course_id' => $course, 'state' => 'ready', 'provider_version' => 0,
        ]);
        $this->postJson(self::API.'/admin/packages/'.$package.'/publish', ['release_id' => $release])->assertOk();
        Config::set([
            'learning.runtime.enabled' => true, 'learning.runtime.postback_user' => 'fixture', 'learning.runtime.postback_secret' => str_repeat('k', 32),
            'learning.provider_sandbox' => true, 'app.url' => 'https://biophlo.example.test',
        ]);
        $runner = $this->mock(LearningRuntime::class);
        $runner->shouldReceive('register')->once();
        $runner->shouldReceive('launch')->twice()->andReturn('https://cloud.scorm.com/api/cloud/registration/launch/synthetic');
        $this->actingAs($learner);
        $request = ['course_id' => $course, 'request_id' => $this->id()];
        $attempt = $this->postJson(self::API.'/learning/launches', $request)->assertCreated()->json('data.attempt_id');
        $this->postJson(self::API.'/learning/launches', array_replace($request, ['request_id' => $this->id()]))
            ->assertCreated()->assertJsonPath('data.attempt_id', $attempt);
        $snapshot = [
            'id' => $attempt, 'updated' => now()->utc()->toIso8601String(), 'registrationCompletion' => 'COMPLETED',
            'course' => ['id' => PackageImports::courseKey($package), 'version' => 0], 'registrationCompletionAmount' => 1,
            'learner' => ['id' => hash_hmac('sha256', 'biophlo-scorm-learner:'.$learner->id, Config::string('app.key'))],
        ];
        $path = self::API.'/integrations/runtime/events';
        $this->postJson($path, $snapshot)->assertUnauthorized();
        $headers = ['Authorization' => 'Basic '.base64_encode('fixture:'.str_repeat('k', 32))];
        $this->postJson($path, $snapshot, $headers)->assertNoContent();
        $this->postJson($path, $snapshot, $headers)->assertNoContent();
        $this->assertSame(1, DB::table('biophlo.runtime_events')->where('attempt_id', $attempt)->count());
        $this->getJson(self::API.'/me/progress')->assertOk()->assertJsonCount(0, 'data');
        $runner->shouldReceive('progress')->twice()->with($attempt)->andReturn($snapshot);
        $progress = app(RuntimeProgress::class);
        $this->assertTrue($progress->reconcileOne());
        $progress->acceptSnapshot($attempt, array_replace($snapshot, ['updated' => now()->subHour()->utc()->toIso8601String(), 'registrationCompletion' => 'INCOMPLETE']));
        $this->getJson(self::API.'/me/attempts')->assertOk()->assertJsonPath('data.0.completion', 'completed')
            ->assertJsonPath('data.0.success', null)->assertJsonPath('data.0.score', null);
        $this->getJson(self::API.'/me/dashboard')->assertOk()->assertJsonPath('data.completed_courses', 1);
        $this->artisan('sandbox:scorm-check', [
            'attempt' => $attempt, '--confirm-sandbox' => true, '--completion' => 'completed',
            '--success' => 'not-reported', '--score' => 'not-reported', '--require-postback' => true,
        ])->assertSuccessful();
        $this->actingAs($this->fixtureUser());
        $this->getJson(self::API.'/me/progress')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_package_update_and_rollback_do_not_repin_existing_attempts(): void
    {
        $admin = $this->fixtureUser('admin');
        $first = $this->fixtureUser();
        $second = $this->fixtureUser();
        $third = $this->fixtureUser();
        [$course, $release] = $this->published($admin);
        foreach ([$first, $second, $third] as $learner) {
            $this->grant($learner, $course);
        }
        $versions = [$this->id(), $this->id()];
        foreach ($versions as $version => $package) {
            DB::table('biophlo.package_versions')->insert([
                'id' => $package, 'created_by' => $admin->id, 'sha256' => str_repeat((string) $version, 64),
                'standard' => 'scorm_2004', 'course_id' => $course, 'state' => 'ready', 'provider_version' => $version,
            ]);
        }
        Config::set('learning.runtime.enabled', true);
        $runner = $this->mock(LearningRuntime::class);
        $runner->shouldReceive('register')->twice()->withArgs(fn (string $id, string $key, int $v): bool => Str::isUuid($id) && $key === PackageImports::courseKey($versions[0]) && $v === 0);
        $runner->shouldReceive('register')->once()->withArgs(fn (string $id, string $key, int $v): bool => Str::isUuid($id) && $key === PackageImports::courseKey($versions[1]) && $v === 1);
        $runner->shouldReceive('launch')->times(5)->andReturn('https://cloud.scorm.com/api/cloud/registration/launch/synthetic');
        $publish = function (string $package) use ($admin, $release): void {
            $this->actingAs($admin)->postJson(self::API.'/admin/packages/'.$package.'/publish', ['release_id' => $release])->assertOk();
        };
        $launch = fn (User $learner) => $this->actingAs($learner)->postJson(self::API.'/learning/launches', ['course_id' => $course, 'request_id' => $this->id()])->assertCreated()->json('data.attempt_id');

        $publish($versions[0]);
        $original = $launch($first);
        $publish($versions[1]);
        $this->assertSame($original, $launch($first));
        $updated = $launch($second);
        $publish($versions[0]);
        $this->assertSame($updated, $launch($second));
        $rolledBack = $launch($third);

        foreach ([[$original, 0], [$updated, 1], [$rolledBack, 0]] as [$attempt, $version]) {
            $this->assertDatabaseHas('biophlo.runtime_attempts', ['id' => $attempt, 'course_version_id' => $release, 'package_id' => $versions[$version]]);
        }
    }

    public function test_rewards_and_redemptions_are_idempotent_and_private(): void
    {
        $admin = $this->fixtureUser('admin');
        $learner = $this->fixtureUser();
        [$course] = $this->published($admin);
        $badge = $this->id();
        DB::table('biophlo.badge_definitions')->insert([
            'id' => $badge, 'name' => 'Biology explorer', 'course_id' => $course, 'image_media_id' => $this->id(),
            'criterion_type' => 'manual', 'active' => true,
        ]);
        $data = ['badge_id' => $badge, 'learner_id' => $learner->id, 'reason' => 'Verified practice activity', 'client_request_id' => $this->id()];
        $award = $this->postJson(self::API.'/admin/badge-awards', $data)->assertOk()->json('data.id');
        $this->postJson(self::API.'/admin/badge-awards', $data)->assertOk()->assertJsonPath('data.id', $award);
        $rule = $this->postJson(self::API.'/admin/reward-rules', ['name' => 'Free biology', 'required_badges' => 1, 'reward_kind' => 'free_course', 'target_id' => $course, 'active' => true])
            ->assertCreated()->json('data.id');
        $this->actingAs($learner);
        $this->getJson(self::API.'/me/badges')->assertOk()->assertJsonPath('data.0.id', $award);
        $this->getJson(self::API.'/me/rewards')->assertOk()->assertJsonPath('data.0.eligible', true);
        $path = self::API.'/me/rewards/'.$rule.'/redeem';
        $request = ['request_id' => $this->id()];
        $first = $this->postJson($path, $request)->assertCreated()->json('data.id');
        $this->postJson($path, $request)->assertCreated()->assertJsonPath('data.id', $first);
        $this->postJson($path, ['request_id' => $this->id()])->assertConflict();
        $this->getJson(self::API.'/me/courses/'.$course)->assertOk()->assertJsonPath('data.access_active', true);
        $this->actingAs($this->fixtureUser());
        $this->getJson(self::API.'/me/badges/'.$award)->assertNotFound();
        $this->actingAs($admin);
        $this->postJson(self::API.'/admin/student-badges/'.$award.'/revoke', ['reason' => 'incorrect_award'])->assertOk();
        $this->assertDatabaseHas('biophlo.security_audit', ['action' => 'badge.revoked', 'target_id' => $award]);
    }

    public function test_communication_checks_participants_and_support_assignment(): void
    {
        $admin = $this->fixtureUser('admin');
        $instructor = $this->fixtureUser('instructor');
        $learner = $this->fixtureUser();
        $stranger = $this->fixtureUser();
        [$course] = $this->published($admin, ['instructor_id' => $instructor->id]);
        $this->grant($learner, $course);
        $this->actingAs($learner);
        $question = $this->postJson(self::API.'/questions', [
            'course_id' => $course, 'title' => 'Why are cells small?', 'body' => 'Can you explain the role of surface area?', 'request_id' => $this->id(),
        ])->assertCreated()->json('data.id');
        $thread = $this->postJson(self::API.'/conversations', ['course_id' => $course])->assertCreated()->json('data.id');
        $path = self::API.'/conversations/'.$thread.'/messages';
        $data = ['body' => 'Can we review the lesson?', 'request_id' => $this->id()];
        $this->postJson($path, array_replace($data, ['body' => 'Contact me at fixture@example.test']))->assertUnprocessable();
        $message = $this->postJson($path, $data)->assertCreated()->json('data.id');
        $this->postJson($path, $data)->assertCreated()->assertJsonPath('data.id', $message);
        $this->getJson(self::API.'/conversations')->assertOk()->assertJsonPath('data.0.id', $thread);
        $ticket = $this->postJson(self::API.'/me/tickets', ['title' => 'Need help', 'body' => 'My course is not loading.', 'request_id' => $this->id()])
            ->assertCreated()->json('data.id');
        $this->actingAs($stranger);
        $this->getJson($path)->assertNotFound();
        $this->getJson(self::API.'/questions/'.$question.'/answers')->assertNotFound();
        $this->getJson(self::API.'/me/tickets/'.$ticket.'/messages')->assertNotFound();
        $this->actingAs($instructor);
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_mine', false);
        $this->postJson(self::API.'/conversations/'.$thread.'/read', ['post_id' => $message])->assertOk();
        $this->actingAs($admin);
        $this->getJson($path)->assertNotFound();
        $this->postJson(self::API.'/admin/conversations/'.$thread.'/moderate', ['operation' => 'review', 'reason' => 'safeguarding'])
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::API.'/admin/tickets/'.$ticket)->assertNotFound();
        $this->patchJson(self::API.'/admin/tickets/'.$ticket, ['assignee_id' => $admin->id, 'state' => 'closed'])->assertOk();
        $this->getJson(self::API.'/admin/tickets/'.$ticket.'/messages')->assertOk()->assertJsonCount(1, 'data');
        $this->assertDatabaseHas('biophlo.security_audit', ['action' => 'communication.moderated', 'target_id' => $thread]);
    }

    public function test_reports_export_and_bulk_import_use_server_metrics_and_permissions(): void
    {
        Storage::fake('biophlo-private');
        $admin = $this->fixtureUser('admin');
        $learner = $this->fixtureUser();
        $other = $this->fixtureUser();
        [$course] = $this->published($admin, ['title' => '=Formula-like title']);
        $path = self::API.'/admin/imports/enrollments';
        $rows = [['course_id' => $course, 'learner_id' => $learner->id], ['invalid' => 'not persisted']];
        $this->postJson($path, ['dry_run' => true, 'rows' => $rows])->assertOk()->assertJsonPath('data.rows.0.state', 'ready');
        $this->assertDatabaseMissing('biophlo.enrollments', ['learner_id' => $learner->id]);
        $job = $this->postJson($path, ['dry_run' => false, 'rows' => $rows, 'request_id' => $this->id()])->assertAccepted()->json('data.id');
        $this->assertTrue(app(BulkOperations::class)->processOne());
        $this->getJson(self::API.'/admin/imports/'.$job)->assertOk()->assertJsonPath('data.result.rows.0.state', 'applied')
            ->assertJsonPath('data.result.rows.1.state', 'rejected');
        $this->getJson(self::API.'/admin/reports/course-performance')->assertOk()->assertJsonPath('data.0.enrollments', 1);
        $export = $this->postJson(self::API.'/admin/exports', ['report_type' => 'course-performance', 'request_id' => $this->id()])
            ->assertAccepted()->json('data.id');
        $this->assertTrue(app(ExportJobs::class)->processOne());
        $csv = Storage::disk('biophlo-private')->get(ExportJobs::objectKey($export));
        $this->assertStringContainsString("'=Formula-like title", $csv);
        $link = $this->getJson(self::API.'/admin/exports/'.$export)->assertOk()->assertJsonPath('data.state', 'ready')->json('data.download_url');
        $this->get($link)->assertOk();
        $this->actingAs($other);
        $this->get($link)->assertForbidden();
        $this->postJson(self::API.'/events', ['type' => 'completion', 'consent' => true])->assertUnprocessable();
        $this->postJson(self::API.'/events', ['type' => 'acquisition', 'consent' => true])->assertAccepted();
        $this->postJson(self::API.'/events', ['type' => 'acquisition', 'consent' => true])->assertAccepted();
        $this->actingAs($admin);
        $this->getJson(self::API.'/admin/analytics/acquisition')->assertOk()->assertJsonPath('data.0.total', 1);
    }

    public function test_mail_outbox_is_deduplicated_and_payload_is_removed_after_delivery(): void
    {
        Config::set(['mail.delivery.enabled' => true, 'mail.delivery.key' => 'test-key']);
        $vendorId = $this->id();
        Http::preventStrayRequests();
        Http::fake(['https://api.resend.com/emails' => Http::response(['id' => $vendorId])]);
        $mail = app(MailOutbox::class);
        $mail->enqueue('security', 'fixture@example.test', 'Synthetic security notice', now()->addHour());
        $mail->enqueue('security', 'fixture@example.test', 'Synthetic security notice', now()->addHour());
        $this->assertSame(1, DB::table('biophlo.mail_outbox')->count());
        $this->assertStringNotContainsString('Synthetic security notice', DB::table('biophlo.mail_outbox')->soleValue('encrypted_content'));
        $this->assertTrue($mail->workOne());
        $this->assertFalse($mail->workOne());
        Http::assertSent(fn (ProviderRequest $request): bool => $request->hasHeader('Idempotency-Key') && $request['to'] === ['fixture@example.test']);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('biophlo.mail_outbox', ['state' => 'sent', 'provider_id' => $vendorId, 'encrypted_content' => null]);
    }

    public function test_sandbox_email_requires_signed_results_and_suppresses_a_bounced_address(): void
    {
        $key = str_repeat('s', 32);
        Config::set([
            'app.url' => 'https://biophlo.example.test', 'learning.provider_sandbox' => true,
            'mail.delivery.enabled' => true, 'mail.delivery.key' => 'fixture', 'mail.delivery.webhook_secret' => 'whsec_'.base64_encode($key),
        ]);
        $sandbox = app(ProviderSandbox::class);
        $first = $sandbox->queueMail();
        $vendor = ['delivered' => $this->id(), 'bounced' => $this->id()];
        $mail = app(MailOutbox::class);
        Http::preventStrayRequests();
        Http::fake(['https://api.resend.com/emails' => function (ProviderRequest $request) use ($vendor) {
            $address = $request['to'][0] ?? null;
            $this->assertContains($address, ['delivered@resend.dev', 'bounced@resend.dev']);

            return Http::response(['id' => $vendor[explode('@', $address)[0]]]);
        }]);
        $this->assertTrue($mail->workOne());
        $this->assertTrue($mail->workOne());
        $path = self::API.'/integrations/mail/events';
        foreach ($vendor as $scenario => $providerId) {
            $raw = json_encode(['type' => 'email.'.$scenario, 'data' => ['email_id' => $providerId]], JSON_THROW_ON_ERROR);
            $event = 'msg_'.$scenario;
            $time = (string) now()->timestamp;
            $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_SVIX_ID' => $event, 'HTTP_SVIX_TIMESTAMP' => $time];
            $this->assertFalse($sandbox->mailObserved($first[$scenario], $scenario));
            $this->call('POST', $path, [], [], [], $headers + ['HTTP_SVIX_SIGNATURE' => 'v1,invalid'], $raw)->assertUnauthorized();
            $this->assertFalse($sandbox->mailObserved($first[$scenario], $scenario));
            $signed = $headers + ['HTTP_SVIX_SIGNATURE' => 'v1,'.base64_encode(hash_hmac('sha256', $event.'.'.$time.'.'.$raw, $key, true))];
            $this->call('POST', $path, [], [], [], $signed, $raw)->assertNoContent();
            $this->call('POST', $path, [], [], [], $signed, $raw)->assertNoContent();
        }
        $this->assertDatabaseCount('biophlo.delivery_events', 2);
        $this->artisan('sandbox:mail-check', $first)->assertSuccessful();
        $retry = $mail->enqueue('sandbox_check', 'bounced@resend.dev', 'Synthetic retry after verified bounce', now()->addHour());
        $wrongRecipient = $mail->enqueue('sandbox_check', 'fixture@example.test', 'Synthetic guard check', now()->addHour());
        $this->assertTrue($mail->workOne());
        $this->assertTrue($mail->workOne());
        foreach ([$retry, $wrongRecipient] as $blocked) {
            $this->assertDatabaseHas('biophlo.mail_outbox', ['id' => $blocked, 'state' => 'suppressed', 'provider_id' => null, 'encrypted_content' => null]);
        }
        Http::assertSentCount(2);
    }

    public function test_scheduler_health_distinguishes_missing_recent_and_stale_ticks(): void
    {
        Cache::forget(DeploymentChecks::HEARTBEAT);
        $url = self::API.'/health/scheduler';
        $this->getJson($url)->assertServiceUnavailable();
        $this->getJson(self::API.'/health/ready')->assertOk();
        $this->artisan('ops:heartbeat')->assertSuccessful();
        $this->getJson($url)->assertOk()->assertExactJson(['status' => 'ok']);
        $this->travel(4)->minutes();
        $this->getJson($url)->assertServiceUnavailable();
        $this->travelBack();
    }

    public function test_runtime_role_cannot_modify_audit_or_grant_history(): void
    {
        foreach ([
            'UPDATE biophlo.security_audit SET details = details WHERE false',
            'DELETE FROM biophlo.security_audit WHERE false',
            'UPDATE biophlo.access_grants SET ends_at = ends_at WHERE false',
            'DELETE FROM biophlo.analytics_events WHERE false',
        ] as $statement) {
            try {
                DB::transaction(fn () => DB::statement($statement));
                $this->fail('An immutable table accepted a restricted operation.');
            } catch (QueryException $error) {
                $this->assertSame('42501', $error->getCode());
            }
        }
    }

    public function test_competing_connection_cannot_acquire_the_same_reward_lock(): void
    {
        $admin = $this->fixtureUser('admin');
        $learner = $this->fixtureUser();
        [$course] = $this->published($admin);
        $badge = $this->id();
        DB::table('biophlo.badge_definitions')->insert([
            'id' => $badge, 'name' => 'Study milestone', 'course_id' => $course, 'image_media_id' => $this->id(),
            'criterion_type' => 'manual', 'active' => true,
        ]);
        app(Achievements::class)->award($admin, $badge, $learner->id, 'Verified milestone', $this->id());
        $probe = DB::connection('pgsql_migrations')->transaction(fn () => DB::connection('pgsql_migrations')
            ->scalar('SELECT pg_try_advisory_xact_lock(772190, hashtext(?))', [$learner->id]));
        $this->assertFalse($probe);
    }

    public function test_queue_timestamps_do_not_round_due_jobs_up_to_the_next_second(): void
    {
        $columns = DB::table('information_schema.columns')->where('table_schema', 'biophlo')
            ->whereIn('table_name', ['package_versions', 'mail_outbox', 'bulk_jobs', 'export_jobs'])
            ->where('column_name', 'run_after')->pluck('datetime_precision')->all();
        $this->assertSame([6, 6, 6, 6], $columns);
    }

    /** @param array<string, mixed> $extra @return array{string, string} */
    private function published(User $admin, array $extra = []): array
    {
        $this->actingAs($admin);
        $base = self::API.'/admin/courses';
        $id = $this->postJson($base, $extra + [
            'slug' => 'fixture-'.Str::lower((string) Str::ulid()), 'title' => 'Fixture course', 'locale' => 'en',
            'short_description' => 'An approved outline.', 'visibility' => 'public',
        ])->assertCreated()->json('data.id');
        $module = $this->postJson($base.'/'.$id.'/modules', ['title' => 'Fixture module'])->assertCreated()->json('data.id');
        $this->postJson(self::API.'/admin/modules/'.$module.'/lessons', ['title' => 'Fixture lesson', 'type' => 'article'])->assertCreated();
        $release = $this->postJson($base.'/'.$id.'/publish')->assertOk()->json('data.current_version_id');

        return [$id, $release];
    }

    private function grant(User $learner, string $course): void
    {
        $this->postJson(self::API.'/admin/enrollments', ['course_id' => $course, 'learner_id' => $learner->id, 'request_id' => $this->id(), 'reason' => 'staff_approval'])
            ->assertCreated();
    }

    private function id(): string
    {
        return (string) Str::uuid7();
    }
}
