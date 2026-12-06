<?php

namespace App\Contracts;

interface LearningRuntime
{
    /** @param resource $archive */
    public function import(string $course, $archive): string;

    public function importedVersion(string $course): ?int;

    /** @return array{state: 'pending'|'ready'|'failed', version?: int} */
    public function importStatus(string $course, string $job): array;

    public function register(string $registration, string $course, int $version, string $pseudonym): void;

    public function launch(string $registration): string;

    /** @return array<string, mixed> */
    public function progress(string $registration): array;
}
