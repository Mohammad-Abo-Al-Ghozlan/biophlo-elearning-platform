<?php

namespace App\Services\Runtime;

use App\Contracts\LearningRuntime;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class ScormCloud implements LearningRuntime
{
    public const ORIGIN = 'https://cloud.scorm.com';

    /** @param resource $archive */
    public function import(string $course, $archive): string
    {
        $response = $this->client()->timeout(75)->attach('file', $archive, 'course.zip')->post(
            '/courses/importJobs/upload?'.http_build_query(['courseId' => $course, 'mayCreateNewVersion' => 'false']),
        );
        $id = $response->json('result');
        if (! $response->successful() || ! is_string($id) || $id === '' || strlen($id) > 180) {
            throw new RuntimeException('Runtime package upload did not return a job.');
        }

        return $id;
    }

    public function importedVersion(string $course): ?int
    {
        $response = $this->client()->get('/courses/'.rawurlencode($course));
        if ($response->notFound()) {
            return null;
        }
        $version = $response->json('version');
        if (! $response->successful() || $response->json('id') !== $course || ! is_int($version) || $version !== 0) {
            throw new RuntimeException('Unexpected runtime course version.');
        }

        return $version;
    }

    /** @return array{state: 'pending'|'ready'|'failed', version?: int} */
    public function importStatus(string $course, string $job): array
    {
        $response = $this->client()->get('/courses/importJobs/'.rawurlencode($job));
        if (! $response->successful()) {
            throw new RuntimeException('Runtime import status unavailable.');
        }
        if ($response->json('status') === 'COMPLETE') {
            if ($response->json('importResult.course.id') === $course && $response->json('importResult.course.version') === 0) {
                return ['state' => 'ready', 'version' => 0];
            }

            return ['state' => 'failed'];
        }

        return ['state' => in_array($response->json('status'), ['ERROR', 'FAILED', 'FAILURE'], true) ? 'failed' : 'pending'];
    }

    public function register(string $registration, string $course, int $version, string $pseudonym): void
    {
        $response = $this->client()->post('/registrations', [
            'courseId' => $course,
            'registrationId' => $registration,
            'learner' => ['id' => $pseudonym, 'firstName' => 'Biophlo', 'lastName' => 'Learner'],
            'postBack' => [
                'url' => rtrim(Config::string('app.url'), '/').'/api/v1/integrations/runtime/events',
                'authType' => 'HTTPBASIC',
                'userName' => Config::string('learning.runtime.postback_user'),
                'password' => Config::string('learning.runtime.postback_secret'),
                'resultsFormat' => 'COURSE',
                'legacy' => false,
            ],
        ]);
        if (! $response->successful()) {
            // A concurrent first launch or a lost response may already have registered this UUID.
            $data = $this->progress($registration);
            if (data_get($data, 'course.id') !== $course || data_get($data, 'course.version') !== $version || data_get($data, 'learner.id') !== $pseudonym) {
                throw new RuntimeException('Runtime registration does not match the pinned attempt.');
            }
        }
    }

    public function launch(string $registration): string
    {
        $response = $this->client()->post('/registrations/'.rawurlencode($registration).'/launchLink', [
            'redirectOnExitUrl' => 'blank',
            'expiry' => 120,
        ]);
        $url = $response->json('launchLink');
        if (! $response->successful() || ! is_string($url) || ! self::safeLaunch($url)) {
            throw new RuntimeException('Runtime launch link unavailable.');
        }

        return $url;
    }

    public static function safeLaunch(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 0
            && ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? null) === 'cloud.scorm.com'
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])
            && str_starts_with($parts['path'] ?? '', '/api/cloud/registration/launch/');
    }

    /** @return array<string, mixed> */
    public function progress(string $registration): array
    {
        $response = $this->client()->get('/registrations/'.rawurlencode($registration));
        $data = $response->json();
        if (! $response->successful() || ! is_array($data) || ($data['id'] ?? null) !== $registration) {
            throw new RuntimeException('Runtime status unavailable.');
        }

        return $data;
    }

    private function client(): PendingRequest
    {
        if (! Config::boolean('learning.runtime.enabled') || Config::string('learning.runtime.app_id') === ''
            || Config::string('learning.runtime.app_secret') === '' || Config::string('learning.runtime.postback_user') === ''
            || strlen(Config::string('learning.runtime.postback_secret')) < 32) {
            throw new RuntimeException('The hosted runtime is disabled.');
        }

        return Http::baseUrl(self::ORIGIN.'/api/v2')->acceptJson()->connectTimeout(4)->timeout(12)->withoutRedirecting()
            ->withBasicAuth(Config::string('learning.runtime.app_id'), Config::string('learning.runtime.app_secret'));
    }
}
