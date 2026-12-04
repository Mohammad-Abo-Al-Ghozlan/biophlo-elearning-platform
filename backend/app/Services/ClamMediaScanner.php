<?php

namespace App\Services;

use App\Contracts\MediaScanner;
use App\Enums\MediaScan;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

final class ClamMediaScanner implements MediaScanner
{
    public function scan(string $localPath): MediaScan
    {
        $binary = Config::get('media.scanner');
        if (! is_string($binary) || ! str_starts_with($binary, '/') || ! is_executable($binary)) {
            return MediaScan::Unavailable;
        }
        try {
            $process = new Process([$binary, '--no-summary', '--', $localPath], timeout: 20);
            $process->disableOutput();

            return match ($process->run()) {
                0 => MediaScan::Clean,
                1 => MediaScan::Rejected,
                default => MediaScan::Unavailable,
            };
        } catch (ExceptionInterface) {
            return MediaScan::Unavailable;
        }
    }
}
