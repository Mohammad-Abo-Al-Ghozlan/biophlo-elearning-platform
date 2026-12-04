<?php

namespace Tests\Feature;

use App\Enums\NotificationEvent;
use App\Enums\SecurityNotice;
use App\Http\Middleware\RequireNotificationAccess;
use App\Models\User;
use App\Services\NotificationPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class NotificationApiTest extends PostgresTestCase
{
    private const INBOX = '/api/v1/me/notifications';

    private const PREFERENCES = '/api/v1/me/notification-preferences';

    private const TEMPLATES = '/api/v1/admin/notification-templates';

    private ?string $recipient = null;

    private string $other;

    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();

        $this->recipient = (string) Str::uuid7();
        $this->other = (string) Str::uuid7();
        $this->prefix = 'q06-'.bin2hex(random_bytes(5)).'-';
        $this->actingAs($this->verifiedActor($this->recipient));
        Gate::define(RequireNotificationAccess::MANAGE_TEMPLATES, fn (User $user): bool => $user->id === $this->recipient);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->recipient !== null) {
                $db = DB::connection('pgsql_migrations');
                foreach (['notifications', 'notification_preferences'] as $table) {
                    $db->table('biophlo.'.$table)->whereIn('recipient_id', [$this->recipient, $this->other])->delete();
                }
                $db->table('biophlo.notification_templates')->where('title_template', 'like', $this->prefix.'%')->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_only_the_owner_can_read_mark_unread_and_dismiss_notifications(): void
    {
        $this->createTemplate();
        $publisher = app(NotificationPublisher::class);
        $own = $publisher->publish($this->recipient, NotificationEvent::CourseUpdate, ['course_title' => 'Biology'], 'fr', '/student/courses');
        $foreign = $publisher->publish($this->other, NotificationEvent::CourseUpdate, ['course_title' => 'Chemistry']);
        $security = $publisher->publishSecurityNotice($this->recipient, SecurityNotice::NewSignIn);
        $this->assertNotNull($own);
        $this->assertNotNull($foreign);

        $this->getJson(self::INBOX.'?kind=course&unread=true&per_page=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id)
            ->assertJsonPath('data.0.title', $this->prefix.'Biology')
            ->assertJsonPath('data.0.action_url', '/student/courses')
            ->assertJsonPath('meta.unread_count', 2);
        $foreignPath = self::INBOX.'/'.$foreign->id;
        $this->patchJson($foreignPath, ['read' => true, 'recipient_id' => $this->other])->assertNotFound();
        $this->deleteJson($foreignPath)->assertNotFound();

        $item = self::INBOX.'/'.$own->id;
        $readAt = $this->patchJson($item, ['read' => true])->assertOk()->json('data.read_at');
        $this->assertIsString($readAt);
        $this->patchJson($item, ['read' => true])->assertOk()->assertJsonPath('data.read_at', $readAt);
        $this->getJson(self::INBOX.'?unread=false')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
        $this->patchJson($item, ['read' => false])->assertOk()->assertJsonPath('data.read_at', null);
        $this->postJson(self::INBOX.'/read-all')->assertNoContent();
        $this->getJson(self::INBOX)->assertOk()->assertJsonPath('meta.unread_count', 0);
        $this->assertNull($foreign->refresh()->read_at);

        $this->deleteJson($item)->assertNoContent();
        $this->patchJson($item, ['read' => false])->assertNotFound();
        $this->deleteJson(self::INBOX.'/'.$security->id)->assertConflict();
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $security->id)->assertJsonPath('data.0.essential', true);
    }

    public function test_preferences_control_delivery_and_preserve_essential_security_notices(): void
    {
        $this->createTemplate();
        $this->getJson(self::PREFERENCES)->assertOk()->assertJsonPath('data.course_updates', true);
        $this->patchJson(self::PREFERENCES, ['course_updates' => false])->assertOk()
            ->assertJsonPath('data.course_updates', false)->assertJsonPath('data.weekly_digest', false);
        $this->patchJson(self::PREFERENCES, ['weekly_digest' => true])->assertOk()
            ->assertJsonPath('data.course_updates', false)->assertJsonPath('data.weekly_digest', true);
        $this->patchJson(self::PREFERENCES, ['security_alerts' => false])->assertUnprocessable()->assertJsonValidationErrors('preferences');
        $this->patchJson(self::PREFERENCES, ['recipient_id' => $this->other, 'weekly_digest' => false])->assertUnprocessable();

        $publisher = app(NotificationPublisher::class);
        $this->assertNull($publisher->publish($this->recipient, NotificationEvent::CourseUpdate, ['course_title' => 'Biology']));
        $publisher->publishSecurityNotice($this->recipient, SecurityNotice::PasswordChanged);
        $this->getJson(self::INBOX.'?kind=security')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Account password changed');

        $this->actingAs($this->verifiedActor($this->other));
        $this->getJson(self::PREFERENCES)->assertOk()->assertJsonPath('data.course_updates', true);
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_templates_validate_placeholders_and_reject_stale_edits(): void
    {
        $this->postJson(self::TEMPLATES, $this->fields(['event_key' => 'security_alert']))
            ->assertUnprocessable()->assertJsonValidationErrors('event_key');
        $this->postJson(self::TEMPLATES, $this->fields(['channel' => 'email']))
            ->assertUnprocessable()->assertJsonValidationErrors('channel');
        $this->postJson(self::TEMPLATES, $this->fields(['body_template' => '{{ sender_name }}']))
            ->assertUnprocessable()->assertJsonValidationErrors('body_template');
        $this->postJson(self::TEMPLATES, $this->fields(['body_template' => '{{ course_title | raw }}']))
            ->assertUnprocessable()->assertJsonValidationErrors('body_template');
        $this->postJson(self::TEMPLATES, $this->fields(['body_template' => '<script>example</script>']))
            ->assertUnprocessable()->assertJsonValidationErrors('body_template');

        $id = $this->createTemplate();
        $path = self::TEMPLATES.'/'.$id;
        $this->postJson(self::TEMPLATES, $this->fields(['locale' => 'EN']))->assertConflict();
        $this->getJson(self::TEMPLATES)->assertOk()->assertJsonPath('data.0.placeholders', ['course_title']);
        $this->patchJson($path, ['version' => 1, 'enabled' => false])->assertOk()->assertJsonPath('data.version', 2);
        $this->patchJson($path, ['version' => 1, 'enabled' => true])->assertConflict();
        $this->getJson($path)->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertNull(app(NotificationPublisher::class)->publish($this->recipient, NotificationEvent::CourseUpdate, ['course_title' => 'Biology']));
    }

    public function test_publisher_rejects_untyped_payload_and_unsafe_actions(): void
    {
        $this->createTemplate();
        $publisher = app(NotificationPublisher::class);
        foreach ([
            [['course_title' => 'Biology', 'unexpected' => 'extra'], null, 'payload'],
            [['course_title' => 41], null, 'payload.course_title'],
            [['course_title' => '<img>'], null, 'payload.course_title'],
            [['course_title' => 'Biology'], '//other.test', 'action_url'],
            [['course_title' => 'Biology'], '/%2f/evil', 'action_url'],
        ] as [$payload, $url, $field]) {
            try {
                $publisher->publish($this->recipient, NotificationEvent::CourseUpdate, $payload, 'en', $url);
                $this->fail('Invalid input was accepted.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey($field, $error->errors());
            }
        }
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_localized_templates_override_the_default_and_render_payload_once(): void
    {
        $this->createTemplate();
        $id = $this->postJson(self::TEMPLATES, $this->fields([
            'locale' => 'fr',
            'title_template' => $this->prefix.'FR {{ course_title }}',
        ]))->assertCreated()->json('data.id');
        $publisher = app(NotificationPublisher::class);
        $payload = ['course_title' => 'Title {{ course_title }}'];
        $notice = $publisher->publish($this->recipient, NotificationEvent::CourseUpdate, $payload, 'FR');
        $this->assertNotNull($notice);
        $this->assertSame($this->prefix.'FR Title {{ course_title }}', $notice->title);

        $this->patchJson(self::TEMPLATES.'/'.$id, ['version' => 1, 'enabled' => false])->assertOk();
        $this->assertNull($publisher->publish($this->recipient, NotificationEvent::CourseUpdate, $payload, 'fr'));
        $this->assertNotNull($publisher->publish($this->recipient, NotificationEvent::CourseUpdate, $payload, 'en'));
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(2, 'data');
    }

    private function createTemplate(): string
    {
        return $this->postJson(self::TEMPLATES, $this->fields())
            ->assertCreated()->assertJsonPath('data.version', 1)->json('data.id');
    }

    private function verifiedActor(string $id): User
    {
        return (new User)->forceFill(['id' => $id, 'status' => 'active', 'email_verified_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function fields(array $overrides = []): array
    {
        return $overrides + [
            'event_key' => 'course_update',
            'channel' => 'in_app',
            'locale' => 'en',
            'title_template' => $this->prefix.'{{ course_title }}',
            'body_template' => 'Updates are available for {{ course_title }}.',
            'enabled' => true,
        ];
    }
}
