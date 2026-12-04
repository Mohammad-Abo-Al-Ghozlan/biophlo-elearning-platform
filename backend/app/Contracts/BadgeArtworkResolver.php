<?php

namespace App\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface BadgeArtworkResolver
{
    /**
     * Return C04's verified metadata for a media record the actor can attach as badge artwork.
     *
     * @return array{mime_type: string, size_bytes: int, ready: bool}|null
     */
    public function lookup(Authenticatable $actor, string $mediaId): ?array;
}
