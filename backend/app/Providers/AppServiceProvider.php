<?php

namespace App\Providers;

use App\Contracts\TrustedCourseCompletions;
use App\Infrastructure\Database\PostgresConnectionPolicy;
use App\Services\NoTrustedCourseCompletions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use LogicException;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // R06 replaces this with the authoritative progress adapter.
        $this->app->bind(TrustedCourseCompletions::class, NoTrustedCourseCompletions::class);
    }

    public function boot(): void
    {
        $environment = Config::string('app.env');

        if (! in_array($environment, ['local', 'testing'], true) && Config::boolean('app.debug')) {
            throw new LogicException('APP_DEBUG must be disabled outside local/test.');
        }

        foreach (['pgsql' => 'biophlo_runtime', 'pgsql_migrations' => 'biophlo_migrator'] as $connection => $role) {
            PostgresConnectionPolicy::enforce(
                $environment,
                Config::string("database.connections.{$connection}.host"),
                Config::string("database.connections.{$connection}.sslmode"),
            );

            $username = Config::string("database.connections.{$connection}.username");
            if (preg_match('/^'.preg_quote($role, '/').'(?:\.[a-z0-9]+)?$/D', $username) !== 1) {
                throw new LogicException('PostgreSQL connection does not use its designated database role.');
            }
        }
    }
}
