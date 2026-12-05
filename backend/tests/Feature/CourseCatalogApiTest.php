<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class CourseCatalogApiTest extends PostgresTestCase
{
    private const CATALOG = '/api/v1/courses';

    private const ADMIN = '/api/v1/admin/courses';

    /** @var list<string> */
    private array $courses = [];

    /** @var list<string> */
    private array $taxonomies = [];

    protected function tearDown(): void
    {
        try {
            $db = DB::connection('pgsql_migrations');
            $db->table('biophlo.courses')->whereIn('id', $this->courses)->update(['current_version_id' => null]);
            $db->table('biophlo.course_versions')->whereIn('course_id', $this->courses)->delete();
            $db->table('biophlo.courses')->whereIn('id', $this->courses)->delete();
            $db->table('biophlo.taxonomies')->whereIn('id', $this->taxonomies)->delete();
        } finally {
            parent::tearDown();
        }
    }

    public function test_catalog_requires_a_current_publication_and_hides_unlisted_courses_from_discovery(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
        [$publicId, $publicSlug] = $this->createCourse('Public biology');
        [$unlistedId, $unlistedSlug] = $this->createCourse('Unlisted biology', ['visibility' => 'unlisted']);
        [$privateId, $privateSlug] = $this->createCourse('Private biology', ['visibility' => 'private']);
        [$draftId, $draftSlug] = $this->createCourse('Draft biology');
        [$scheduledId, $scheduledSlug] = $this->createCourse('Scheduled biology');
        [$reviewId, $reviewSlug] = $this->createCourse('Review biology');
        [$archivedId, $archivedSlug] = $this->createCourse('Archived biology');
        [$legacyId, $legacySlug] = $this->createCourse('Legacy biology');
        foreach ([$publicId, $unlistedId, $privateId, $draftId, $archivedId] as $id) {
            $this->publish($id);
        }
        $this->postJson(self::ADMIN.'/'.$draftId.'/publish', ['action' => 'draft'])->assertOk();
        $this->postJson(self::ADMIN.'/'.$archivedId.'/publish', ['action' => 'archive'])->assertOk();
        $this->postJson(self::ADMIN.'/'.$scheduledId.'/publish', [
            'action' => 'schedule', 'publish_at' => now()->addDay()->toIso8601String(),
        ])->assertOk();
        $this->postJson(self::ADMIN.'/'.$reviewId.'/publish', ['action' => 'review'])->assertOk();
        DB::connection('pgsql_migrations')->table('biophlo.courses')->where('id', $legacyId)->update(['status' => 'published']);
        auth()->forgetGuards();

        $this->getJson(self::CATALOG.'?q=biology')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.slug', $publicSlug);
        $this->getJson(self::CATALOG.'/'.$publicSlug)->assertOk()->assertJsonPath('data.id', $publicId);
        $this->getJson(self::CATALOG.'/'.$unlistedSlug)->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
        foreach ([$privateSlug, $draftSlug, $scheduledSlug, $reviewSlug, $archivedSlug, $legacySlug, 'missing-course'] as $slug) {
            $this->getJson(self::CATALOG.'/'.$slug)->assertNotFound();
        }
    }

    public function test_catalog_uses_release_taxonomies_literal_search_and_stable_pagination(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
        $subject = $this->taxonomy('subjects', 'Biology');
        $level = $this->taxonomy('levels', 'Introductory');
        [$firstId] = $this->createCourse('Algae 100% basics', ['subject_id' => $subject]);
        [$secondId, $secondSlug] = $this->createCourse('Zoology', ['subject_id' => $subject, 'level_id' => $level]);
        $firstRelease = $this->publish($firstId);
        $secondRelease = $this->publish($secondId);
        $db = DB::connection('pgsql_migrations');
        $versions = $db->table('biophlo.course_versions');
        (clone $versions)->where('id', $firstRelease)->update(['published_at' => now()->subMinute()]);
        (clone $versions)->where('id', $secondRelease)->update(['published_at' => now()]);
        $db->table('biophlo.taxonomies')->where('id', $subject)->update(['name' => 'Changed after release']);
        auth()->forgetGuards();

        $this->getJson(self::CATALOG.'?subject_id='.strtoupper($subject))->assertOk()
            ->assertJsonPath('data.0.id', $secondId)->assertJsonFragment(['name' => 'Biology', 'id' => $subject])
            ->assertJsonPath('data.1.id', $firstId);
        $this->getJson(self::CATALOG.'?subject_id='.$subject.'&level_id='.$level)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.slug', $secondSlug);
        $this->getJson(self::CATALOG.'?level_id='.$subject)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::CATALOG.'?q=ALGAE%20100%25')->assertOk()->assertJsonPath('data.0.id', $firstId);
        $this->getJson(self::CATALOG.'?q=%25')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::CATALOG.'?q='.rawurlencode("%' OR 1=1 --"))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::CATALOG.'?sort=title&per_page=1')->assertOk()->assertJsonPath('data.0.id', $firstId);
        $this->getJson(self::CATALOG.'?sort=title&per_page=1&page=2')->assertOk()
            ->assertJsonPath('meta', ['page' => 2, 'per_page' => 1, 'total' => 2])->assertJsonPath('data.0.id', $secondId);
        (clone $versions)->whereIn('id', [$firstRelease, $secondRelease])->update(['published_at' => now()]);
        $this->getJson(self::CATALOG.'?per_page=1')->assertOk()->assertJsonPath('data.0.id', min($firstId, $secondId));
        $this->getJson(self::CATALOG.'?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', max($firstId, $secondId));
        $this->getJson(self::CATALOG.'?sort=unsupported&subject_id=bad&page=0&per_page=101&q=a%00b')
            ->assertUnprocessable()->assertJsonValidationErrors(['sort', 'subject_id', 'page', 'per_page', 'q']);
    }

    public function test_detail_projects_ordered_outline_and_preview_metadata_without_restricted_links(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
        $privateUrl = 'https://private.example.test/course-package';
        [$id, $slug, $moduleId] = $this->createCourse('Outline biology', ['canonical_url' => $privateUrl]);
        $this->postJson('/api/v1/admin/modules/'.$moduleId.'/lessons', ['title' => 'Second lesson', 'type' => 'article'])
            ->assertCreated();
        $secondModule = $this->postJson(self::ADMIN.'/'.$id.'/modules', ['title' => 'Second module'])
            ->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/modules/'.$secondModule.'/lessons', ['title' => 'Final lesson', 'type' => 'quiz'])
            ->assertCreated();
        $releaseId = $this->publish($id);
        $release = DB::connection('pgsql_migrations')->table('biophlo.course_versions')->where('id', $releaseId);
        $snapshot = json_decode($release->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
        $snapshot['modules'][0]['storage_key'] = 'private/course-package.zip';
        $snapshot['modules'][0]['lessons'][0]['launch_url'] = $privateUrl;
        $release->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        auth()->forgetGuards();

        $this->getJson(self::CATALOG)->assertOk()->assertJsonPath('data.0.duration_seconds', 120)
            ->assertJsonPath('data.0.lesson_count', 3)->assertJsonPath('data.0.preview_available', true)
            ->assertJsonMissingPath('data.0.modules')->assertJsonMissingPath('data.0.canonical_url');
        $this->getJson(self::CATALOG.'/'.$slug)->assertOk()
            ->assertJsonPath('data.modules.0.title', 'First module')
            ->assertJsonPath('data.modules.0.lessons.0.preview_available', true)
            ->assertJsonPath('data.modules.0.lessons.1.title', 'Second lesson')
            ->assertJsonPath('data.modules.0.lessons.1.preview_available', false)
            ->assertJsonPath('data.modules.1.title', 'Second module')
            ->assertJsonPath('data.modules.1.lessons.0.title', 'Final lesson')
            ->assertJsonMissingPath('data.prerequisites')->assertJsonMissingPath('data.instructor_id')
            ->assertJsonMissingPath('data.modules.0.storage_key')->assertJsonMissingPath('data.modules.0.lessons.0.launch_url')
            ->assertDontSee('private.example.test');
    }

    /**
     * @param  array<string, string>  $attributes
     * @return array{string, string, string}
     */
    private function createCourse(string $title, array $attributes = []): array
    {
        $slug = 'catalog-'.Str::lower((string) Str::ulid());
        $id = $this->postJson(self::ADMIN, $attributes + [
            'slug' => $slug, 'title' => $title, 'locale' => 'en', 'visibility' => 'public',
            'short_description' => 'A release fixture for the public catalog.',
        ])->assertCreated()->json('data.id');
        $this->courses[] = $id;
        $moduleId = $this->postJson(self::ADMIN.'/'.$id.'/modules', ['title' => 'First module'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/modules/'.$moduleId.'/lessons', [
            'title' => 'First lesson', 'type' => 'video', 'duration_seconds' => 120, 'preview_enabled' => true,
        ])->assertCreated();

        return [$id, $slug, $moduleId];
    }

    private function publish(string $id): string
    {
        return $this->postJson(self::ADMIN.'/'.$id.'/publish')->assertOk()->json('data.current_version_id');
    }

    private function taxonomy(string $type, string $name): string
    {
        $id = (string) Str::uuid7();
        $this->taxonomies[] = $id;
        DB::connection('pgsql_migrations')->table('biophlo.taxonomies')->insert([
            'id' => $id, 'type' => $type, 'name' => $name, 'slug' => Str::lower((string) Str::ulid()),
        ]);

        return $id;
    }
}
