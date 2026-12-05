<?php

namespace Tests\Feature;

use App\Contracts\MediaScanner;
use App\Enums\MediaScan;
use App\Enums\TaxonomyType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class ResourceLibraryApiTest extends PostgresTestCase
{
    private const ADMIN_RESOURCES = '/api/v1/admin/resources';

    private const ADMIN_PAPERS = '/api/v1/admin/past-papers';

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        foreach (['private', 'quarantine'] as $disk) {
            Storage::fake('biophlo-'.$disk);
        }
        $this->app->instance(MediaScanner::class, new class implements MediaScanner
        {
            public function scan(string $localPath): MediaScan
            {
                return MediaScan::Clean;
            }
        });
    }

    protected function tearDown(): void
    {
        try {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        } finally {
            $this->travelBack();
            parent::tearDown();
        }
    }

    public function test_public_resource_filters_and_download_only_after_publication(): void
    {
        $admin = $this->fixtureUser('admin');
        $learner = $this->fixtureUser();
        $this->getJson(self::ADMIN_RESOURCES)->assertUnauthorized();
        $this->actingAs($learner);
        $this->postJson(self::ADMIN_RESOURCES, [])->assertForbidden();
        $this->actingAs($admin);
        $media = $this->pdf('cell-diagram');
        $level = $this->fixtureTaxonomy(TaxonomyType::Levels)->id;
        $fields = [
            'slug' => 'cells-guide', 'title' => 'Cell Structures Guide', 'type' => 'study_guide', 'level_id' => $level,
            'visibility' => 'public', 'asset_media_id' => $media, 'body' => 'Read the labels on a sample diagram.',
        ];
        $id = $this->postJson(self::ADMIN_RESOURCES, $fields)->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $path = self::ADMIN_RESOURCES.'/'.$id;
        $download = '/api/v1/resources/'.$id.'/download';
        $this->getJson('/api/v1/resources/cells-guide')->assertNotFound();
        $this->postJson($path.'/publish')->assertUnprocessable()->assertJsonValidationErrors('file_label');
        $this->patchJson($path, ['file_label' => 'Cell diagram study guide (PDF)'])->assertOk();
        $this->postJson($path.'/publish')->assertOk()->assertJsonPath('data.status', 'published');
        $this->patchJson($path, ['title' => 'Locked title'])->assertConflict();
        $this->deleteJson($path)->assertConflict();
        auth()->forgetGuards();

        $this->assertApiPage($this->getJson('/api/v1/resources?q=STRUCTURES&type=study_guide&level_id='.$level), 1, 50, 1, 1)
            ->assertJsonPath('data.0.slug', 'cells-guide')->assertJsonMissingPath('data.0.asset_media_id');
        $this->getJson('/api/v1/resources?type=worksheet')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/resources/cells-guide')->assertOk()->assertJsonPath('data.body', $fields['body'])
            ->assertJsonPath('data.file.label', 'Cell diagram study guide (PDF)')->assertJsonPath('data.license', null);
        $url = $this->getJson($download)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.label', 'Cell diagram study guide (PDF)')->assertJsonMissingPath('data.object_key')->json('data.url');
        $this->get($url)->assertOk()->assertDownload('cell-diagram.pdf');
        $this->getJson('/api/v1/media/'.$media.'/download')->assertUnauthorized();

        $this->actingAs($admin);
        $this->postJson($path.'/publish', ['action' => 'draft'])->assertOk();
        $this->postJson($path.'/publish')->assertOk();
        auth()->forgetGuards();
        $this->getJson($url)->assertNotFound();
        $this->get($this->getJson($download)->assertOk()->json('data.url'))->assertOk()->assertDownload('cell-diagram.pdf');

        $this->actingAs($admin);
        $this->postJson($path.'/publish', ['action' => 'archived'])->assertOk();
        $this->getJson($download)->assertNotFound();
        $this->getJson('/api/v1/resources/cells-guide')->assertNotFound();
        $this->deleteJson($path)->assertNoContent();
        $this->getJson($path)->assertNotFound();
        $this->deleteJson('/api/v1/admin/media/'.$media)->assertNoContent();
    }

    public function test_nonpublic_resources_are_hidden_and_protected_links_bind_to_one_manager(): void
    {
        $admin = $this->fixtureUser('admin');
        $other = $this->fixtureUser('admin');
        $learner = $this->fixtureUser();
        $this->actingAs($admin);
        $media = $this->pdf('private-work');
        foreach (['private', 'unlisted'] as $visibility) {
            $id = $this->postJson(self::ADMIN_RESOURCES, [
                'slug' => $visibility.'-work', 'title' => ucfirst($visibility).' Work',
                'visibility' => $visibility, 'asset_media_id' => $media, 'file_label' => 'Staff PDF',
            ])->assertCreated()->json('data.id');
            $this->postJson(self::ADMIN_RESOURCES.'/'.$id.'/publish')->assertOk();
            $download = '/api/v1/resources/'.$id.'/download';
            $url = $this->getJson($download)->assertOk()->json('data.url');
            $this->get($url)->assertOk()->assertDownload('private-work.pdf');
            $this->actingAs($other);
            $this->getJson($url)->assertNotFound();
            $this->actingAs($learner);
            $this->getJson($download)->assertNotFound();
            auth()->forgetGuards();
            $this->getJson('/api/v1/resources/'.$visibility.'-work')->assertNotFound();
            $this->getJson($download)->assertNotFound();
            $this->getJson($url)->assertNotFound();
            $this->getJson('/api/v1/resources')->assertOk()->assertJsonPath('meta.total', 0);
            $this->actingAs($admin);
        }
        $this->assertApiError($this->deleteJson('/api/v1/admin/media/'.$media), 409, 'media_in_use');
    }

    public function test_papers_validate_typed_taxonomies_and_link_distinct_question_and_mark_scheme_downloads(): void
    {
        $admin = $this->fixtureUser('admin');
        $this->actingAs($admin);
        $board = $this->fixtureTaxonomy(TaxonomyType::ExamBoards)->id;
        $subject = $this->fixtureTaxonomy(TaxonomyType::Subjects)->id;
        $level = $this->fixtureTaxonomy(TaxonomyType::Levels)->id;
        $question = $this->pdf('question-paper');
        $scheme = $this->pdf('mark-scheme');
        $fields = [
            'slug' => 'biology-may-2025', 'title' => 'Biology Paper 1', 'visibility' => 'public', 'year' => 2025,
            'session' => 'May June', 'paper_code' => 'BIO-01', 'marks' => 80,
            'exam_board_id' => $board, 'subject_id' => $subject, 'level_id' => $level,
            'paper_media_id' => $question, 'paper_label' => 'Biology question paper (PDF)',
        ];
        $this->postJson(self::ADMIN_PAPERS, array_replace($fields, ['exam_board_id' => $subject]))
            ->assertUnprocessable()->assertJsonValidationErrors('exam_board_id');
        $this->postJson(self::ADMIN_PAPERS, $fields + ['mark_scheme_media_id' => $question])
            ->assertUnprocessable()->assertJsonValidationErrors('mark_scheme_media_id');
        $id = $this->postJson(self::ADMIN_PAPERS, $fields + ['mark_scheme_media_id' => $scheme])->assertCreated()->json('data.id');
        $path = self::ADMIN_PAPERS.'/'.$id;
        $this->getJson('/api/v1/past-papers')->assertOk()->assertJsonPath('meta.total', 0);
        $this->postJson($path.'/publish')->assertUnprocessable()->assertJsonValidationErrors('mark_scheme_label');
        $this->patchJson($path, ['mark_scheme_label' => 'Biology mark scheme (PDF)'])->assertOk();
        $this->postJson($path.'/publish')->assertOk()->assertJsonPath('data.status', 'published');
        $this->getJson('/api/v1/admin/media/'.$scheme.'/references')->assertOk()->assertJsonPath('data.0.type', 'mark_scheme');
        auth()->forgetGuards();

        $this->assertApiPage($this->getJson('/api/v1/past-papers?board_id='.$board.'&level_id='.$level.'&year=2025&q=bio-01'), 1, 50, 1, 1);
        $this->getJson('/api/v1/past-papers/biology-may-2025')->assertOk()
            ->assertJsonPath('data.available_files.0.label', 'Biology question paper (PDF)')
            ->assertJsonPath('data.available_files.1.label', 'Biology mark scheme (PDF)')
            ->assertJsonMissingPath('data.mark_scheme_media_id');
        $questionUrl = $this->getJson('/api/v1/past-papers/'.$id.'/download?kind=question')->assertOk()->json('data.url');
        $schemeUrl = $this->getJson('/api/v1/past-papers/'.$id.'/download?kind=mark_scheme')->assertOk()->json('data.url');
        $this->get($questionUrl)->assertOk()->assertDownload('question-paper.pdf');
        $this->get($schemeUrl)->assertOk()->assertDownload('mark-scheme.pdf');
        $this->getJson(str_replace('kind=mark_scheme', 'kind=question', $schemeUrl))->assertForbidden();
        $this->travel(6)->minutes();
        $this->getJson($schemeUrl)->assertForbidden();
    }

    private function pdf(string $name): string
    {
        $bytes = "%PDF-1.4\n% Synthetic library fixture\n%%EOF\n";
        $route = '/api/v1/admin/media/uploads';
        $id = $this->postJson($route, ['purpose' => 'private_document', 'mime_type' => 'application/pdf', 'size_bytes' => strlen($bytes)])
            ->assertCreated()->json('data.id');
        $this->postJson($route.'/'.$id.'/content', ['file' => UploadedFile::fake()->createWithContent($name.'.pdf', $bytes)])
            ->assertCreated()->assertJsonPath('data.status', 'ready');

        return $id;
    }
}
