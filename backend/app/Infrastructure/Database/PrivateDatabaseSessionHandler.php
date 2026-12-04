<?php

namespace App\Infrastructure\Database;

use Illuminate\Session\DatabaseSessionHandler;

final class PrivateDatabaseSessionHandler extends DatabaseSessionHandler
{
    /** @param array<string, mixed> $payload */
    protected function addRequestInformation(&$payload): static
    {
        // Keep the framework's user binding and expiry, but do not persist IP or user agent.
        return $this;
    }
}
