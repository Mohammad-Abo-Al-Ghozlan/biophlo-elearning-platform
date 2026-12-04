<?php

namespace App\Providers;

use App\Actions\Auth\CreateLearner;
use App\Infrastructure\Database\PrivateDatabaseSessionHandler;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;

final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Expose only the I01 routes, not the package's other account-management routes.
        Fortify::ignoreRoutes();
    }

    public function boot(): void
    {
        Fortify::createUsersUsing(CreateLearner::class);

        Session::extend('biophlo-database', static fn (Application $app): PrivateDatabaseSessionHandler => new PrivateDatabaseSessionHandler(
            DB::connection('pgsql'),
            Config::string('session.table'),
            Config::integer('session.lifetime'),
            $app,
        ));

        RateLimiter::for('biophlo-login', function (Request $request): array {
            $raw = $request->input('email');
            $email = is_string($raw) ? Str::lower(trim(substr($raw, 0, 254))) : '';
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(20)->by('ip:'.hash('sha256', $ip)),
                Limit::perMinute(5)->by('account:'.hash('sha256', $email.'|'.$ip)),
            ];
        });
        RateLimiter::for('biophlo-registration', static fn (Request $request): Limit => Limit::perMinute(5)->by(
            hash('sha256', (string) $request->ip()),
        ));
        RateLimiter::for('biophlo-verification', static fn (Request $request): Limit => Limit::perMinute(6)->by(
            (string) $request->user('web')?->getAuthIdentifier(),
        ));

        VerifyEmail::createUrlUsing(static function (User $user): string {
            $path = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ], absolute: false);

            // Build email links from the configured origin, not this request's host.
            return rtrim(Config::string('app.url'), '/').$path;
        });
    }
}
