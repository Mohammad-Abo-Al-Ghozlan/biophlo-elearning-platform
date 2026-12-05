<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class StructuredContentApiTest extends PostgresTestCase
{
    private const ADMIN = '/api/v1/admin/content';

    private const PAGES = '/api/v1/pages';

    private const SITE = '/api/v1/site';

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        try {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_pages_use_a_published_snapshot_and_keep_edits_in_the_draft(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
        $admin = self::ADMIN.'/pages/home';
        $public = self::PAGES.'/home';
        $this->getJson(self::ADMIN)->assertOk()->assertJsonPath('data.pages.0.version', 0);
        $this->getJson($admin)->assertNotFound();
        $this->postJson($admin.'/publish', ['version' => 1])->assertNotFound();

        $draft = $this->home(0);
        $this->putJson($admin, $draft)->assertOk()->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.published_version', null)->assertJsonPath('data.blocks.1.type', 'section');
        $this->getJson($public)->assertNotFound();
        $this->postJson($admin.'/publish', ['version' => 1, 'html' => '<script></script>'])
            ->assertUnprocessable()->assertJsonValidationErrors('html');
        $this->postJson($admin.'/publish', ['version' => 1])->assertOk()->assertJsonPath('data.published_version', 1);
        $releasedAt = $this->getJson($public)->assertOk()->assertJsonPath('data.title', 'Biology basics')
            ->assertJsonPath('data.blocks.0.payload.cta.target_path', '/courses#intro')->json('data.published_at');
        $this->assertIsString($releasedAt);
        $this->travel(1)->minutes();
        $this->postJson($admin.'/publish', ['version' => 1])->assertOk();
        $this->getJson($public)->assertOk()->assertJsonPath('data.published_at', $releasedAt);
        $this->travelBack();

        $edit = $this->home(1, 'A revised home page');
        $edit['blocks'] = [$edit['blocks'][0]];
        $this->putJson($admin, $edit)->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.published_version', 1);
        $this->putJson($admin, $edit)->assertConflict();
        $this->postJson($admin.'/publish', ['version' => 1])->assertConflict();
        $this->getJson($admin)->assertOk()->assertJsonPath('data.title', 'A revised home page')->assertJsonCount(1, 'data.blocks');
        $this->getJson($public)->assertOk()->assertJsonPath('data.title', 'Biology basics')->assertJsonCount(2, 'data.blocks');
        $this->postJson($admin.'/publish', ['version' => 2])->assertOk();
        auth()->forgetGuards();
        $this->getJson($public)->assertOk()->assertJsonPath('data.title', 'A revised home page')
            ->assertJsonPath('data.version', 2)->assertJsonCount(1, 'data.blocks')->assertJsonMissingPath('data.published_version');
    }

    public function test_navigation_and_footer_publish_independently(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
        $nav = self::ADMIN.'/menus/navigation';
        $footer = self::ADMIN.'/menus/footer';
        $links = [['label' => 'Home', 'target_path' => '/'], ['label' => 'About', 'target_path' => '/about']];
        $groups = [['heading' => 'Policies', 'links' => [['label' => 'Privacy', 'target_path' => '/legal/privacy']]]];
        $this->getJson(self::SITE)->assertOk()->assertExactJson(['data' => [
            'navigation' => ['links' => []], 'footer' => ['groups' => [], 'copyright' => null],
        ]]);
        $this->putJson($nav, ['version' => 0, 'links' => $links])->assertOk()
            ->assertJsonPath('data.version', 1)->assertJsonPath('data.published_version', null);
        $this->putJson($footer, ['version' => 0, 'groups' => $groups, 'copyright' => 'BIOPHLO'])
            ->assertOk()->assertJsonPath('data.version', 1);
        $this->getJson(self::SITE)->assertOk()->assertJsonPath('data.navigation.links', [])->assertJsonPath('data.footer.groups', []);
        $this->postJson($nav.'/publish', ['version' => 1])->assertOk();
        $this->getJson(self::SITE)->assertOk()->assertJsonPath('data.navigation.links', $links)->assertJsonPath('data.footer.groups', []);
        $this->postJson($footer.'/publish', ['version' => 1])->assertOk();

        $newLinks = array_reverse($links);
        $this->putJson($nav, ['version' => 1, 'links' => $newLinks])->assertOk();
        $this->getJson($nav)->assertOk()->assertJsonPath('data.links', $newLinks);
        $this->getJson(self::SITE)->assertOk()->assertJsonPath('data.navigation.links', $links)
            ->assertJsonPath('data.footer.groups.0.heading', 'Policies')->assertJsonPath('data.footer.groups.0.links', $groups[0]['links']);
        $this->postJson($nav.'/publish', ['version' => 1])->assertConflict();
        $this->postJson($nav.'/publish', ['version' => 2])->assertOk();
        auth()->forgetGuards();
        $this->getJson(self::SITE)->assertOk()->assertJsonPath('data.navigation.links', $newLinks)
            ->assertJsonPath('data.footer.copyright', 'BIOPHLO');
    }

    public function test_page_types_require_their_own_fields_and_legal_dates(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
        $legal = self::ADMIN.'/pages/privacy';
        $policy = ['version' => 0, 'title' => 'Privacy policy', 'blocks' => [
            ['type' => 'legal_section', 'payload' => ['heading' => 'Overview', 'body' => "Practice policy.\nSecond paragraph."]],
        ]];
        $this->putJson($legal, $policy)->assertUnprocessable()->assertJsonValidationErrors('effective_on');
        $this->putJson($legal, $policy + ['effective_on' => '2026-02-30'])->assertUnprocessable()->assertJsonValidationErrors('effective_on');
        $this->putJson($legal, $policy + ['effective_on' => '2026-12-05'])->assertOk();
        $this->postJson($legal.'/publish', ['version' => 1])->assertOk();
        $this->getJson(self::PAGES.'/privacy')->assertOk()->assertJsonPath('data.kind', 'legal')
            ->assertJsonPath('data.effective_on', '2026-12-05')->assertJsonPath('data.blocks.0.payload.body', "Practice policy.\nSecond paragraph.");

        $this->putJson(self::ADMIN.'/pages/about', $this->home(0))->assertUnprocessable()->assertJsonValidationErrors('blocks.0.type');
        $this->putJson(self::ADMIN.'/pages/about', ['version' => 0, 'title' => 'About', 'blocks' => [
            ['type' => 'section', 'payload' => ['heading' => 'About', 'body' => 'How the course works.']],
        ]])->assertOk();
        $this->putJson(self::ADMIN.'/pages/instructor', ['version' => 0, 'title' => 'Instructor', 'blocks' => [
            ['type' => 'profile', 'payload' => ['name' => 'Fixture Instructor', 'role' => 'Educator', 'bio' => 'An introduction.']],
        ]])->assertOk();
        $this->postJson(self::ADMIN.'/pages/instructor/publish', ['version' => 1])->assertOk();
        $this->getJson(self::PAGES.'/instructor')->assertOk()->assertJsonPath('data.blocks.0.payload.name', 'Fixture Instructor');
        $this->putJson(self::ADMIN.'/pages/unknown', $this->home(0))->assertNotFound();
        $this->getJson(self::PAGES.'/unknown')->assertNotFound();
    }

    public function test_unsafe_markup_links_and_unknown_fields_are_rejected(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
        $page = self::ADMIN.'/pages/home';
        $draft = $this->home(0, '<script>alert(1)</script>');
        $draft['blocks'][0]['payload']['summary'] = '<img src=x onerror=alert(1)>';
        $draft['blocks'][0]['payload']['cta']['target_path'] = 'javascript:alert(1)';
        $draft['blocks'][1]['payload']['html'] = '<b>Unsafe</b>';
        $draft['published_version'] = 9;
        $this->assertApiError($this->putJson($page, $draft), 422)->assertJsonValidationErrors([
            'title', 'blocks.0.payload.summary', 'blocks.0.payload.cta.target_path', 'blocks.1.payload', 'published_version',
        ]);
        $this->getJson($page)->assertNotFound();

        foreach (['//external.example/path', '/%2Fexternal.example', '/\\external.example', '/about/../admin'] as $path) {
            $this->putJson(self::ADMIN.'/menus/navigation', ['version' => 0, 'links' => [['label' => 'Link', 'target_path' => $path]]])
                ->assertUnprocessable()->assertJsonValidationErrors('links.0.target_path');
        }
    }

    public function test_content_management_requires_a_verified_content_manager(): void
    {
        $this->getJson(self::ADMIN)->assertUnauthorized();
        $this->actingAs($this->fixtureUser('instructor'));
        $this->getJson(self::ADMIN)->assertForbidden();
        $this->putJson(self::ADMIN.'/pages/home', $this->home(0))->assertForbidden();
        $this->postJson(self::ADMIN.'/menus/footer/publish', ['version' => 1])->assertForbidden();
        $this->actingAs($this->fixtureUser('admin', verified: false));
        $this->getJson(self::ADMIN)->assertForbidden();
    }

    /** @return array<string, mixed> */
    private function home(int $version, string $title = 'Biology basics'): array
    {
        return ['version' => $version, 'title' => $title, 'blocks' => [
            ['type' => 'hero', 'payload' => ['heading' => 'Biology', 'summary' => 'Course overview',
                'cta' => ['label' => 'Browse courses', 'target_path' => '/courses#intro']]],
            ['type' => 'section', 'payload' => ['heading' => 'Topics', 'body' => 'Explore cell structure.']],
        ]];
    }
}
