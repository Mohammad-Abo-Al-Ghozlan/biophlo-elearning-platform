<?php

namespace Tests\Feature;

use App\Enums\TaxonomyType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class TaxonomyApiTest extends PostgresTestCase
{
    private const PUBLIC_ENDPOINT = '/api/v1/taxonomies';

    private const ADMIN_ENDPOINT = '/api/v1/admin/taxonomies';

    private ?string $prefix = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix = 'c01-'.bin2hex(random_bytes(5)).'-';
    }

    protected function tearDown(): void
    {
        try {
            if ($this->prefix !== null) {
                DB::table('biophlo.taxonomies')->where('slug', 'like', $this->prefix.'%')->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_public_lists_only_active_rows_in_stable_order_with_bounded_pagination(): void
    {
        $this->seedValue('subjects', 'last', 20);
        $this->seedValue('subjects', 'bravo', 5);
        $this->seedValue('subjects', 'alpha', 5);
        $this->seedValue('subjects', 'hidden', 0, false);
        $this->seedValue('exam-boards', 'cambridge', 0);

        $first = $this->assertApiPage($this->getJson(self::PUBLIC_ENDPOINT.'?type=subjects&per_page=2'), 1, 2, 3, 2)
            ->assertJsonPath('data.0.slug', $this->slug('alpha'))
            ->assertJsonPath('data.1.slug', $this->slug('bravo'));
        $first->assertJsonMissing(['slug' => $this->slug('hidden')]);
        $this->assertApiPage($this->getJson(self::PUBLIC_ENDPOINT.'?type=subjects&per_page=2&page=2'), 2, 2, 3, 1)
            ->assertJsonPath('data.0.slug', $this->slug('last'));
        $this->assertApiPage($this->getJson(self::PUBLIC_ENDPOINT.'?type=subjects&per_page=2&page=3'), 3, 2, 3, 0)
            ->assertJsonPath('data', []);
        $this->getJson(self::PUBLIC_ENDPOINT)
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.type', 'exam-boards')
            ->assertJsonMissing(['slug' => $this->slug('hidden')]);
        $this->getJson(self::PUBLIC_ENDPOINT.'?type=grades')
            ->assertOk()
            ->assertExactJson(['data' => [], 'meta' => ['page' => 1, 'per_page' => 50, 'total' => 0]]);
    }

    public function test_manager_can_create_edit_archive_restore_and_delete_a_value_from_any_type(): void
    {
        $this->actAsManager();

        foreach (['subjects', 'categories', 'curricula', 'exam-boards', 'grades', 'levels'] as $type) {
            $collection = self::ADMIN_ENDPOINT.'/'.$type;
            $id = $this->postJson($collection, $this->fields('biology'))
                ->assertCreated()
                ->assertJsonPath('data.type', $type)
                ->assertJsonPath('data.is_active', true)
                ->assertJsonPath('data.sort_order', 0)
                ->json('data.id');
            $this->assertTrue(Str::isUuid($id));
            $entry = $collection.'/'.$id;

            $this->getJson($entry)->assertOk()->assertJsonPath('data.id', $id);
            $this->patchJson($entry, ['name' => 'Updated', 'is_active' => false, 'sort_order' => 10])
                ->assertOk()
                ->assertExactJson(['data' => [
                    'id' => $id,
                    'type' => $type,
                    'name' => 'Updated',
                    'slug' => $this->slug('biology'),
                    'is_active' => false,
                    'sort_order' => 10,
                ]]);
            $this->getJson($collection)->assertOk()->assertJsonPath('data.0.is_active', false);
            $this->getJson(self::PUBLIC_ENDPOINT.'?type='.$type)->assertOk()->assertJsonCount(0, 'data');
            $this->patchJson($entry, ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
            $this->getJson(self::PUBLIC_ENDPOINT.'?type='.$type)->assertOk()->assertJsonPath('data.0.id', $id);
            $this->deleteJson($entry)->assertNoContent();
            $this->getJson($entry)->assertNotFound();
            $this->deleteJson($entry)->assertNotFound();
        }
    }

    public function test_slug_is_unique_per_type_even_if_archived_and_on_update(): void
    {
        $this->actAsManager();
        $subjects = self::ADMIN_ENDPOINT.'/subjects';
        $this->postJson($subjects, $this->fields('biology') + ['is_active' => false])->assertCreated();
        $this->postJson($subjects, $this->fields('biology'))->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->postJson(self::ADMIN_ENDPOINT.'/categories', $this->fields('biology'))->assertCreated();

        $id = $this->postJson($subjects, $this->fields('genetics'))->assertCreated()->json('data.id');
        $this->patchJson($subjects.'/'.$id, ['slug' => $this->slug('biology')])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->getJson($subjects.'/'.$id)->assertOk()->assertJsonPath('data.slug', $this->slug('genetics'));
    }

    public function test_invalid_queries_fields_and_cross_type_ids_are_rejected(): void
    {
        $this->assertApiError($this->getJson(self::PUBLIC_ENDPOINT.'?type=unknown'), 422)->assertJsonValidationErrors('type');
        $this->assertApiError($this->getJson(self::PUBLIC_ENDPOINT.'?page=0&per_page=101'), 422)
            ->assertJsonValidationErrors(['page', 'per_page']);

        $subjects = self::ADMIN_ENDPOINT.'/subjects';
        $this->assertApiError($this->get($subjects), 401);
        $this->actingAs($this->fixtureUser());
        $this->assertApiError($this->get($subjects), 403);
        $this->actAsManager();
        $this->postJson($subjects, [
            'name' => '<bad>',
            'slug' => 'Bad Slug',
            'sort_order' => -1,
            'is_active' => 'yes',
            'type' => 'grades',
            'id' => null,
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'slug', 'sort_order', 'is_active', 'type', 'id']);
        $this->assertApiError($this->postJson($subjects, []), 422)->assertJsonValidationErrors(['name', 'slug']);
        $this->getJson(self::ADMIN_ENDPOINT.'/unknown')->assertNotFound();
        $this->getJson($subjects.'/not-a-uuid')->assertNotFound();

        $id = $this->postJson($subjects, $this->fields('biology'))->assertCreated()->json('data.id');
        $wrongType = self::ADMIN_ENDPOINT.'/grades/'.$id;
        $this->assertApiError($this->getJson($wrongType), 404);
        $this->patchJson($wrongType, ['is_active' => false])->assertNotFound();
        $this->deleteJson($wrongType)->assertNotFound();
        $this->getJson($subjects.'/'.$id)->assertOk()->assertJsonPath('data.is_active', true);
    }

    public function test_postgres_blocks_referenced_deletion_but_allows_archiving(): void
    {
        $this->actAsManager();
        $subjects = self::ADMIN_ENDPOINT.'/subjects';
        $id = $this->postJson($subjects, $this->fields('biology'))->assertCreated()->json('data.id');
        $entry = $subjects.'/'.$id;

        $courseId = $this->postJson('/api/v1/admin/courses', [
            'slug' => $this->slug('course'), 'title' => 'Reference course fixture', 'locale' => 'en', 'subject_id' => $id,
        ])->assertCreated()->json('data.id');
        try {
            $this->assertApiError($this->deleteJson($entry), 409, 'taxonomy_in_use');
            $this->patchJson($entry, ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
            $this->assertApiError($this->deleteJson($entry), 409, 'taxonomy_in_use');
            $this->assertDatabaseHas('biophlo.course_taxonomies', ['course_id' => $courseId, 'taxonomy_id' => $id]);
        } finally {
            DB::table('biophlo.courses')->where('id', $courseId)->delete();
        }

        $this->deleteJson($entry)->assertNoContent();
    }

    private function actAsManager(): void
    {
        $this->actingAs($this->fixtureUser('admin'));
    }

    /** @return array{name: string, slug: string} */
    private function fields(string $suffix): array
    {
        return ['name' => ucfirst($suffix), 'slug' => $this->slug($suffix)];
    }

    private function slug(string $suffix): string
    {
        return $this->prefix.$suffix;
    }

    private function seedValue(string $type, string $suffix, int $order, bool $active = true): void
    {
        $this->fixtureTaxonomy(TaxonomyType::from($type), $this->fields($suffix) + [
            'sort_order' => $order,
            'is_active' => $active,
        ]);
    }
}
