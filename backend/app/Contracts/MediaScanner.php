<?php

namespace App\Contracts;

use App\Enums\MediaScan;

interface MediaScanner
{
    public function scan(string $localPath): MediaScan;
}
