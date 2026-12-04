<?php

namespace Tests\Unit;

use App\Infrastructure\Database\PostgresConnectionPolicy;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PostgresConnectionPolicyTest extends TestCase
{
    public function test_it_accepts_verified_tls_and_only_explicit_local_loopback_without_tls(): void
    {
        PostgresConnectionPolicy::enforce('production', 'db.example.test', 'verify-full');
        PostgresConnectionPolicy::enforce('testing', '127.0.0.1', 'disable');
        PostgresConnectionPolicy::enforce('local', '::1', 'disable');
        $this->addToAssertionCount(3);
    }

    #[DataProvider('rejectedConnections')]
    public function test_it_rejects_unverified_database_connections(string $environment, string $host, string $mode): void
    {
        $this->expectException(LogicException::class);
        PostgresConnectionPolicy::enforce($environment, $host, $mode);
    }

    /** @return array<string, array{string, string, string}> */
    public static function rejectedConnections(): array
    {
        return [
            'skips hostname verification' => ['production', 'db.example.test', 'verify-ca'],
            'does not verify certificate' => ['production', 'db.example.test', 'require'],
            'permits downgrade' => ['staging', 'db.example.test', 'prefer'],
            'hosted loopback cleartext' => ['production', '127.0.0.1', 'disable'],
            'remote local development cleartext' => ['local', 'db.example.test', 'disable'],
            'hostname list' => ['testing', '127.0.0.1,db.example.test', 'disable'],
        ];
    }
}
