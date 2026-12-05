<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('postgres')]
final class FoundationFixtureSeederTest extends PostgresTestCase
{
    private const COMMAND = 'fixtures:seed-foundation';

    public function test_seed_is_repeatable_and_uses_the_course_publication_workflow(): void
    {
        $db = DB::connection('pgsql_migrations');
        $db->beginTransaction();
        try {
            $this->artisan(self::COMMAND)->expectsOutput('Foundation fixtures are ready.')->assertSuccessful();
            $public = $db->table('biophlo.courses')->where('slug', 'fixture-cells')->first();
            $draft = $db->table('biophlo.courses')->where('slug', 'fixture-ecosystems')->first();
            $release = $db->table('biophlo.course_versions')->where('id', $public->current_version_id)->first();
            $learner = $db->table('biophlo.users')->where('email', 'learner-a@biophlo.example.test')->first();
            $this->assertSame('published', $public->status);
            $this->assertSame('public', $public->visibility);
            $this->assertSame('draft', $draft->status);
            $this->assertSame('private', $draft->visibility);
            $this->assertSame($public->id, $release->course_id);
            $snapshot = json_decode($release->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('Reading a Cell Diagram', $snapshot['modules'][0]['lessons'][0]['title']);
            $this->assertTrue($snapshot['modules'][0]['lessons'][0]['preview_enabled']);
            $this->assertFalse(Hash::check('Fixture security passphrase!', $learner->password));

            $db->table('biophlo.courses')->where('id', $draft->id)->update(['title' => 'Edited local fixture']);
            $this->artisan(self::COMMAND)->assertSuccessful();
            $fixtures = json_decode(file_get_contents(database_path('fixtures/foundation.json')), true, flags: JSON_THROW_ON_ERROR);
            foreach (['users', 'courses', 'course_modules', 'course_lessons', 'resources', 'cohorts', 'cohort_members'] as $table) {
                $ids = array_column($fixtures[$table], 'id');
                $this->assertSame(count($ids), $db->table('biophlo.'.$table)->whereIn('id', $ids)->count(), $table);
            }
            $categoryIds = array_column($fixtures['categories'], 'id');
            $this->assertSame(count($categoryIds), $db->table('biophlo.taxonomies')->where('type', 'categories')->whereIn('id', $categoryIds)->count());
            $this->assertSame(1, $db->table('biophlo.course_versions')->where('course_id', $public->id)->count());
            $this->assertSame($release->id, $db->table('biophlo.courses')->where('id', $public->id)->value('current_version_id'));
            $this->assertSame('Edited local fixture', $db->table('biophlo.courses')->where('id', $draft->id)->value('title'));
            $this->assertSame($learner->password, $db->table('biophlo.users')->where('id', $learner->id)->value('password'));
            $this->assertDatabaseHas('biophlo.resources', [
                'slug' => 'fixture-cell-diagram-guide', 'course_id' => $public->id,
                'category_id' => $snapshot['taxonomies'][0]['id'], 'status' => 'published',
            ], 'pgsql_migrations');
            $this->assertDatabaseHas('biophlo.users', ['email' => 'learner-unverified@biophlo.example.test', 'email_verified_at' => null], 'pgsql_migrations');
            $this->assertDatabaseHas('biophlo.users', ['email' => 'learner-suspended@biophlo.example.test', 'status' => 'suspended'], 'pgsql_migrations');
            $shared = $db->table('biophlo.users')->where('email', 'learner-b@biophlo.example.test')->value('id');
            $this->assertSame(2, $db->table('biophlo.cohort_members')->where('learner_id', $shared)->count());
            $this->assertSame('pgsql', DB::getDefaultConnection());
        } finally {
            $db->rollBack();
        }
    }

    public function test_conflicting_slug_rolls_back_the_whole_seed(): void
    {
        $db = DB::connection('pgsql_migrations');
        $db->beginTransaction();
        try {
            $categoryId = (string) Str::uuid7();
            $db->table('biophlo.taxonomies')->insert([
                'id' => $categoryId, 'type' => 'categories', 'slug' => 'fixture-cell-biology', 'name' => 'Existing category',
            ]);
            $this->artisan(self::COMMAND)->assertFailed();
            $this->assertDatabaseMissing('biophlo.users', ['email' => 'publisher@biophlo.example.test'], 'pgsql_migrations');
            $this->assertDatabaseHas('biophlo.taxonomies', ['id' => $categoryId, 'name' => 'Existing category'], 'pgsql_migrations');
        } finally {
            $db->rollBack();
        }
    }

    public function test_seed_rejects_deployed_environments_and_remote_connections(): void
    {
        Config::set('app.env', 'production');
        $this->artisan(self::COMMAND)->assertFailed();

        Config::set('app.env', 'testing');
        Config::set('database.connections.pgsql_migrations.host', 'remote-db.example.test');
        $this->artisan(self::COMMAND)->assertFailed();
    }
}
