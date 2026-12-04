<?php

namespace Tests\Feature;

use App\Contracts\BadgeArtworkResolver;
use App\Contracts\MediaScanner;
use App\Enums\MediaScan;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class MediaStorageApiTest extends PostgresTestCase
{
    private const UPLOADS = '/api/v1/admin/media/uploads';

    /** @var list<string> */
    private array $intents = [];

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
            if ($this->intents !== []) {
                $db = DB::connection('pgsql_migrations');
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
