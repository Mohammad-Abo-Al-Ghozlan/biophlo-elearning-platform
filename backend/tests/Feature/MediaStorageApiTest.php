<?php

namespace Tests\Feature;

use App\Contracts\BadgeArtworkResolver;
use App\Contracts\MediaScanner;
use App\Enums\MediaScan;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class MediaStorageApiTest extends PostgresTestCase
{
    private const UPLOADS = '/api/v1/admin/media/uploads';

    private const LIBRARY = '/api/v1/admin/media';

    /** @var list<string> */
    private array $intents = [];

    /** @var list<string> */
    private array $courses = [];

    /** @var list<string> */
    private array $badges = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['private', 'public', 'quarantine'] as $disk) {
            Storage::fake('biophlo-'.$disk);
        }
    }

    protected function tearDown(): void
    {
        try {
            $db = DB::connection('pgsql_migrations');
            $db->table('biophlo.badge_definitions')->whereIn('id', $this->badges)->delete();
            $db->table('biophlo.courses')->whereIn('id', $this->courses)->update(['current_version_id' => null]);
            $db->table('biophlo.course_versions')->whereIn('course_id', $this->courses)->delete();
            $db->table('biophlo.courses')->whereIn('id', $this->courses)->delete();
            if ($this->intents !== []) {
                $db->table('biophlo.media')->whereIn('id', $this->intents)->delete();
                $db->table('biophlo.upload_intents')->whereIn('id', $this->intents)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_private_upload_intent_and_download_are_bound_to_the_account(): void
    {
        $owner = $this->fixtureUser('instructor');
        $other = $this->fixtureUser('instructor');
        $this->actingAs($owner);
        $bytes = $this->png();
        $intent = $this->intent('badge_artwork', 'image/png', strlen($bytes));
        $path = self::UPLOADS.'/'.$intent.'/content';
        $this->actingAs($other);
        $this->postJson($path, ['file' => UploadedFile::fake()->createWithContent('fixture.png', $bytes)])->assertNotFound();
        $this->actingAs($owner);
        $this->postJson($path, ['file' => UploadedFile::fake()->createWithContent('renamed.png', str_repeat('A', strlen($bytes)))])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson($path, ['file' => UploadedFile::fake()->createWithContent('fixture.png', $bytes)])
            ->assertCreated()->assertJsonPath('data.status', 'ready');
        $this->postJson($path, ['file' => UploadedFile::fake()->createWithContent('fixture.png', $bytes)])->assertConflict();

        $download = '/api/v1/media/'.$intent.'/download';
        $url = $this->getJson($download)->assertOk()->json('data.url');
        $this->get($url)->assertOk()->assertDownload('fixture.png')->assertHeader('Content-Type', 'image/png');
        $this->getJson('/api/v1/media/'.$intent.'/image')->assertNotFound();
        $this->assertSame('image/png', app(BadgeArtworkResolver::class)->lookup($owner, $intent)['mime_type']);

        $this->actingAs($other);
        $this->getJson($download)->assertNotFound();
        $this->getJson($url)->assertNotFound();
        $this->actingAs($owner);
        $this->travel(6)->minutes();
        $this->getJson($url)->assertForbidden();
    }

    public function test_unscanned_document_is_not_downloadable_and_scanner_rejections_consume_the_intent(): void
    {
        $scanner = new class implements MediaScanner
        {
            public MediaScan $verdict = MediaScan::Unavailable;

            public function scan(string $localPath): MediaScan
            {
                return $this->verdict;
            }
        };
        $this->app->instance(MediaScanner::class, $scanner);
        $this->actingAs($this->fixtureUser('admin'));
        $pdf = "%PDF-1.4\n% Synthetic file\n%%EOF\n";
        $id = $this->intent('private_document', 'application/pdf', strlen($pdf));
        $this->postJson(self::UPLOADS.'/'.$id.'/content', ['file' => UploadedFile::fake()->createWithContent('sample.pdf', $pdf)])
            ->assertAccepted()->assertJsonPath('data.status', 'quarantined');
        $key = DB::table('biophlo.media')->where('id', $id)->value('object_key');
        Storage::disk('biophlo-quarantine')->assertExists($key);
        Storage::disk('biophlo-private')->assertMissing($key);
        $this->getJson('/api/v1/media/'.$id.'/download')->assertNotFound();

        $scanner->verdict = MediaScan::Rejected;
        $rejected = $this->intent('badge_artwork', 'image/png', strlen($this->png()));
        $path = self::UPLOADS.'/'.$rejected.'/content';
        $this->postJson($path, ['file' => UploadedFile::fake()->createWithContent('fixture.png', $this->png())])->assertUnprocessable();
        $this->assertDatabaseMissing('biophlo.media', ['id' => $rejected]);
        $this->assertDatabaseHas('biophlo.upload_intents', ['id' => $rejected, 'status' => 'rejected']);

        $scanner->verdict = MediaScan::Clean;
        $this->artisan('media:rescan', ['id' => $id])->assertSuccessful();
        $this->getJson('/api/v1/media/'.$id.'/download')->assertOk();
        Storage::disk('biophlo-quarantine')->assertMissing($key);
    }

    public function test_library_search_and_archive_keep_account_scope_and_revoke_signed_access(): void
    {
        $owner = $this->fixtureUser('instructor');
        $admin = $this->fixtureUser('admin');
        $this->actingAs($admin);
        $other = $this->image('public_image');
        $this->actingAs($owner);
        $id = $this->image();
        $item = self::LIBRARY.'/'.$id;
        $this->assertApiPage($this->getJson(self::LIBRARY), 1, 50, 1, 1)->assertJsonPath('data.0.id', $id);
        $this->getJson(self::LIBRARY.'/'.$other)->assertNotFound();
        $this->patchJson(self::LIBRARY.'/'.$other, ['alt_text' => 'Foreign edit'])->assertNotFound();
        $this->patchJson($item, ['alt_text' => '<b>raw HTML</b>', 'tags' => ['same', 'same'], 'visibility' => 'public'])
            ->assertUnprocessable()->assertJsonValidationErrors(['alt_text', 'tags.0', 'visibility']);
        $this->patchJson($item, ['alt_text' => 'Cell membrane', 'tags' => ['cell-biology', 'figure']])->assertOk()
            ->assertJsonPath('data.tags', ['cell-biology', 'figure'])->assertJsonMissingPath('data.object_key');
        $this->assertApiPage($this->getJson(self::LIBRARY.'?q=MEMBRANE&kind=image&tag=cell-biology'), 1, 50, 1, 1)
            ->assertJsonPath('data.0.id', $id)->assertJsonMissingPath('data.0.sha256');
        $this->getJson(self::LIBRARY.'?q=%25')->assertOk()->assertJsonPath('meta.total', 0);

        $download = '/api/v1/media/'.$id.'/download';
        $signed = $this->getJson($download)->assertOk()->json('data.url');
        $this->patchJson($item, ['archived' => true])->assertOk()->assertJsonPath('data.status', 'archived');
        $this->getJson($signed)->assertNotFound();
        $this->getJson($download)->assertNotFound();
        $this->getJson(self::LIBRARY)->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::LIBRARY.'?status=archived')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->patchJson($item, ['archived' => false, 'tags' => [], 'alt_text' => null])->assertOk()
            ->assertJsonPath('data.status', 'ready')->assertJsonPath('data.tags', [])->assertJsonPath('data.alt_text', null);
        $this->getJson($download)->assertOk();
        $this->actingAs($this->fixtureUser());
        $this->getJson(self::LIBRARY)->assertForbidden();
        $this->patchJson($item, ['tags' => 'invalid'])->assertForbidden();
        $this->actingAs($admin);
        $this->assertApiPage($this->getJson(self::LIBRARY.'?per_page=1'), 1, 1, 2, 1);
        $publicImage = '/api/v1/media/'.$other.'/image';
        $this->get($publicImage)->assertOk();
        $this->patchJson(self::LIBRARY.'/'.$other, ['archived' => true])->assertOk();
        $this->get($publicImage)->assertNotFound();
    }

    public function test_draft_and_released_course_covers_are_real_media_references(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
        $cover = $this->image('public_image');
        $private = $this->image();
        $course = $this->course();
        $item = self::LIBRARY.'/'.$cover;
        $path = '/api/v1/admin/courses/'.$course;
        $this->patchJson($path, ['cover_media_id' => $private])->assertUnprocessable()->assertJsonValidationErrors('cover_media_id');
        $this->patchJson($path, ['cover_media_id' => $cover])->assertOk()->assertJsonPath('data.cover_media_id', $cover);
        $this->getJson($item.'/references')->assertOk()->assertJsonPath('data.0.type', 'course_cover')->assertJsonPath('data.0.target_id', $course);
        $this->assertApiError($this->deleteJson($item), 409, 'media_in_use');
        $this->assertApiError($this->patchJson($item, ['archived' => true]), 409, 'media_in_use');

        $module = $this->postJson($path.'/modules', ['title' => 'Introduction'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/admin/modules/'.$module.'/lessons', ['title' => 'Cells', 'type' => 'article'])->assertCreated();
        $release = $this->postJson($path.'/publish')->assertOk()->json('data.current_version_id');
        $this->getJson($item)->assertOk()->assertJsonPath('data.reference_count', 2);
        $slug = DB::table('biophlo.courses')->where('id', $course)->value('slug');
        $url = $this->getJson('/api/v1/courses/'.$slug)->assertOk()->json('data.cover_image_url');
        $this->assertSame('/api/v1/media/'.$cover.'/image', $url);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->postJson($path.'/publish', ['action' => 'draft'])->assertOk();
        $this->patchJson($path, ['cover_media_id' => null])->assertOk()->assertJsonPath('data.cover_media_id', null);
        $this->getJson($item.'/references')->assertOk()->assertJsonPath('data.0.type', 'course_version_cover')
            ->assertJsonPath('data.0.target_id', $release);
        $this->assertApiError($this->deleteJson($item), 409, 'media_in_use');
    }

    public function test_badge_artwork_replacement_updates_media_references_and_retirement_preserves_them(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
        $first = $this->image();
        $second = $this->image();
        $badge = $this->postJson('/api/v1/admin/badges', [
            'name' => 'Media fixture badge', 'course_id' => $this->course(), 'image_media_id' => $first, 'criteria' => ['type' => 'manual'],
        ])->assertCreated()->json('data.id');
        $this->badges[] = $badge;
        $this->getJson(self::LIBRARY.'/'.$first.'/references')->assertOk()->assertJsonPath('data.0.type', 'badge_artwork')
            ->assertJsonPath('data.0.target_id', $badge);
        $this->assertApiError($this->deleteJson(self::LIBRARY.'/'.$first), 409, 'media_in_use');
        try {
            DB::connection('pgsql_migrations')->table('biophlo.media')->where('id', $first)->delete();
            $this->fail('The media reference foreign key allowed deletion.');
        } catch (QueryException $error) {
            $this->assertSame('23503', $error->getCode());
        }
        $this->patchJson('/api/v1/admin/badges/'.$badge, ['image_media_id' => $second])->assertOk();
        $this->deleteJson(self::LIBRARY.'/'.$first)->assertNoContent();
        $this->deleteJson('/api/v1/admin/badges/'.$badge)->assertNoContent();
        $this->assertApiError($this->deleteJson(self::LIBRARY.'/'.$second), 409, 'media_in_use');
    }

    public function test_deletion_revokes_delivery_and_can_retry_storage_purge(): void
    {
        $this->actingAs($this->fixtureUser('instructor'));
        $id = $this->image();
        $key = DB::table('biophlo.media')->where('id', $id)->value('object_key');
        $item = self::LIBRARY.'/'.$id;
        $download = '/api/v1/media/'.$id.'/download';
        $signed = $this->getJson($download)->assertOk()->json('data.url');
        $store = Storage::disk('biophlo-private');
        $unavailable = Mockery::mock(FilesystemAdapter::class);
        $unavailable->shouldReceive('delete')->with($key)->once()->andReturnFalse();
        Storage::set('biophlo-private', $unavailable);
        try {
            $this->deleteJson($item)->assertServiceUnavailable();
            $this->getJson($item)->assertNotFound();
            $this->getJson($signed)->assertNotFound();
            $this->getJson($download)->assertNotFound();
        } finally {
            Storage::set('biophlo-private', $store);
        }
        $this->deleteJson($item)->assertNoContent();
        Storage::disk('biophlo-private')->assertMissing($key);
        $this->assertDatabaseMissing('biophlo.media', ['id' => $id]);
    }

    private function image(string $purpose = 'badge_artwork'): string
    {
        $bytes = $this->png();
        $id = $this->intent($purpose, 'image/png', strlen($bytes));
        $this->postJson(self::UPLOADS.'/'.$id.'/content', ['file' => UploadedFile::fake()->createWithContent('fixture.png', $bytes)])
            ->assertCreated();

        return $id;
    }

    private function course(): string
    {
        $id = $this->postJson('/api/v1/admin/courses', [
            'slug' => 'media-'.Str::lower((string) Str::ulid()), 'title' => 'Media fixture course', 'locale' => 'en',
            'short_description' => 'A fixture with real artwork references.', 'visibility' => 'public',
        ])->assertCreated()->json('data.id');
        $this->courses[] = $id;

        return $id;
    }

    private function intent(string $purpose, string $mime, int $bytes): string
    {
        $id = $this->postJson(self::UPLOADS, ['purpose' => $purpose, 'mime_type' => $mime, 'size_bytes' => $bytes])
            ->assertCreated()->json('data.id');
        $this->intents[] = $id;

        return $id;
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/b1sAAAAASUVORK5CYII=');
    }
}
