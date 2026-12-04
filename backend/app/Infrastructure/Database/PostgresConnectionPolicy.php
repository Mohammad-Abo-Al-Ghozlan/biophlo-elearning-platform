<?php

namespace App\Infrastructure\Database;

use LogicException;

final class PostgresConnectionPolicy
{
    public static function enforce(string $environment, string $host, string $mode): void
    {
        if ($mode === 'verify-full') {
            return;
        }

        if ($mode === 'disable' && in_array($environment, ['local', 'testing'], true)
            && in_array($host, ['127.0.0.1', '::1'], true)) {
            return;
        }

        throw new LogicException('PostgreSQL must use verify-full TLS outside local/test loopback.');
    }
}
