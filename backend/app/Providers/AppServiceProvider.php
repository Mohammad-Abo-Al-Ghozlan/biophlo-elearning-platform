<?php

namespace App\Providers;

use App\Contracts\BadgeArtworkResolver;
use App\Contracts\LearningRuntime;
use App\Contracts\ManualBadgeAwarder;
use App\Contracts\MediaScanner;
use App\Contracts\TrustedCourseCompletions;
use App\Infrastructure\Database\PostgresConnectionPolicy;
use App\Services\Achievements;
use App\Services\ClamMediaScanner;
use App\Services\MediaVault;
use App\Services\Runtime\ScormCloud;
use App\Services\Runtime\TrustedProgress;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use LogicException;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TrustedCourseCompletions::class, TrustedProgress::class);
        $this->app->bind(LearningRuntime::class, ScormCloud::class);
        $this->app->bind(ManualBadgeAwarder::class, Achievements::class);
        $this->app->bind(BadgeArtworkResolver::class, MediaVault::class);
        $this->app->bind(MediaScanner::class, ClamMediaScanner::class);
    }

    public function boot(): void
    {
        $environment = Config::string('app.env');

        if (! in_array($environment, ['local', 'testing'], true) && Config::boolean('app.debug')) {
            throw new LogicException('APP_DEBUG must be disabled outside local/test.');
        }
        if (! in_array($environment, ['local', 'testing'], true)) {
            $parts = parse_url(rtrim(Config::string('app.url'), '/'));
            if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
                || array_intersect(['user', 'pass', 'path', 'query', 'fragment'], array_keys($parts)) !== []) {
                throw new LogicException('Production APP_URL must be one HTTPS origin.');
            }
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
