<?php

namespace App\Services;

use App\Enums\TaxonomyType;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;

final class FoundationFixtureSeeder
{
    private const CONNECTION = 'pgsql_migrations';

    public function __construct(
        private readonly CoursePrerequisiteGraph $graph,
        private readonly CoursePublication $publication,
        private readonly AccessPolicy $access,
    ) {}

    public function seed(): void
    {
        $database = match (Config::string('app.env')) {
            'local' => 'biophlo_dev',
            'testing' => 'biophlo_ci',
            default => null,
        };
        $prefix = 'database.connections.'.self::CONNECTION.'.';
        if ($database === null || Config::string($prefix.'database') !== $database
            || ! in_array(Config::string($prefix.'host'), ['127.0.0.1', '::1'], true)
            || Config::string($prefix.'username') !== 'biophlo_migrator') {
            throw new LogicException('Fixtures require the local biophlo_dev or testing biophlo_ci database on loopback.');
        }

        $fixtures = $this->fixtures();
        DB::usingConnection(self::CONNECTION, function () use ($database, $fixtures): void {
            if (DB::scalar('SELECT current_database()') !== $database) {
                throw new LogicException('The connected database does not match the fixture database.');
            }

            $this->graph->readLocked(function () use ($fixtures): void {
                DB::select('SELECT pg_advisory_xact_lock(?, ?)', [CoursePrerequisiteGraph::LOCK_NAMESPACE, 6]);
                $this->persist($fixtures);
            });
        });
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function fixtures(): array
    {
        $path = database_path('fixtures/foundation.json');
        if (! is_readable($path) || ($json = file_get_contents($path)) === false) {
            throw new LogicException('The foundation fixture manifest is missing or unreadable.');
        }
        $fixtures = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (($fixtures['fixture_version'] ?? null) !== 1) {
            throw new LogicException('The foundation fixture manifest version is unsupported.');
        }
        unset($fixtures['fixture_version']);
        foreach (['users', 'categories', 'courses', 'course_modules', 'course_lessons', 'resources', 'cohorts', 'cohort_members'] as $key) {
            if (! is_array($fixtures[$key] ?? null) || ! array_is_list($fixtures[$key])) {
                throw new LogicException("Invalid foundation fixture list: {$key}.");
            }
        }

        return $fixtures;
    }

    /** @param array<string, list<array<string, mixed>>> $fixtures */
    private function persist(array $fixtures): void
    {
        foreach ($fixtures['users'] as $user) {
            $this->seedUser($user);
        }

        $categoryType = TaxonomyType::Categories->value;
        foreach ($fixtures['categories'] as $category) {
            $this->insertRecord('taxonomies', $category + ['type' => $categoryType, 'updated_at' => $category['created_at']], ['type', 'slug']);
        }

        $releases = [];
        foreach ($fixtures['courses'] as $course) {
            $inserted = $this->insertRecord('courses', Arr::except($course, ['category_id', 'status', 'published_at']) + [
                'locale' => 'en', 'updated_at' => $course['created_at'],
            ], ['slug']);
            if ($inserted) {
                DB::table('biophlo.course_taxonomies')->insert([
                    'course_id' => $course['id'], 'taxonomy_id' => $course['category_id'], 'taxonomy_type' => $categoryType,
                ]);
                DB::table('biophlo.course_instructors')->insert([
                    'course_id' => $course['id'], 'instructor_id' => $course['instructor_id'], 'created_at' => $course['created_at'],
                ]);
                if ($course['status'] === 'published') {
                    $releases[] = $course['id'];
                }
            }
        }

        foreach ($fixtures['course_modules'] as $module) {
            $this->insertRecord('course_modules', $module + ['updated_at' => $module['created_at']], ['course_id']);
        }
        foreach ($fixtures['course_lessons'] as $lesson) {
            $this->insertRecord('course_lessons', $lesson + ['updated_at' => $lesson['created_at']], ['module_id']);
        }
        foreach ($fixtures['resources'] as $resource) {
            $this->insertRecord('resources', $resource + ['updated_at' => $resource['created_at']], ['slug']);
        }
        foreach ($fixtures['cohorts'] as $cohort) {
            $this->insertRecord('cohorts', $cohort + ['status' => 'active', 'updated_at' => $cohort['created_at']], []);
        }
        foreach ($fixtures['cohort_members'] as $member) {
            $this->insertRecord('cohort_members', $member, ['cohort_id', 'learner_id']);
        }

        if ($releases !== []) {
            $publisher = User::query()->where('email', 'publisher@biophlo.example.test')->firstOrFail();
            if (! $this->access->allows($publisher, 'publish-course')) {
                throw new LogicException('The synthetic publisher lacks the course publication permission.');
            }
            foreach ($releases as $courseId) {
                $this->publication->transition($courseId, $publisher, 'publish', null);
            }
        }
    }

    /** @param array<string, mixed> $fixture */
    private function seedUser(array $fixture): void
    {
        if (! preg_match('/\A[a-z0-9-]+@biophlo\.example\.test\z/', $fixture['email'])
            || ! in_array($fixture['role'], ['learner', 'instructor', 'admin'], true)) {
            throw new LogicException('Foundation fixture accounts must use synthetic addresses and known roles.');
        }

        $existing = DB::table('biophlo.users')->where('id', $fixture['id'])->value('email');
        if ($existing !== null) {
            if ($existing !== $fixture['email']) {
                throw new LogicException('A fixture user ID is already assigned to a different address.');
            }

            return;
        }

        $this->insertRecord('users', Arr::only($fixture, ['id', 'email', 'status', 'email_verified_at', 'created_at']) + [
            'name' => $fixture['display_name'], 'password' => Hash::make(Str::random(64)),
            'updated_at' => $fixture['created_at'],
        ], ['email']);
        $roleId = DB::table('biophlo.roles')->where('key', $fixture['role'])->value('id');
        DB::table('biophlo.user_roles')->insert(['user_id' => $fixture['id'], 'role_id' => $roleId]);
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<string>  $identity
     */
    private function insertRecord(string $table, array $record, array $identity): bool
    {
        $query = DB::table('biophlo.'.$table);
        $existing = (clone $query)->where('id', $record['id'])->first();
        if ($existing !== null) {
            foreach ($identity as $field) {
                if ($existing->{$field} !== $record[$field]) {
                    throw new LogicException("A foundation fixture conflicts with an existing {$table} record.");
                }
            }

            return false;
        }

        try {
            $query->insert($record);
        } catch (UniqueConstraintViolationException $error) {
            throw new LogicException("A foundation fixture conflicts with an existing {$table} record.", previous: $error);
        }

        return true;
    }
}
