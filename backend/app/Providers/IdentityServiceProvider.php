<?php

namespace App\Providers;

use App\Actions\Auth\CreateLearner;
use App\Infrastructure\Database\PrivateDatabaseSessionHandler;
use App\Models\User;
use App\Services\Identity\AccountTokens;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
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

        RateLimiter::for('biophlo-api', static fn (Request $request): Limit => Limit::perMinute(120)->by(
            hash('sha256', (string) ($request->user()?->getAuthIdentifier() ?? $request->ip())),
        ));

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

        RateLimiter::for('biophlo-recovery', static function (Request $request): array {
            $address = $request->input('email');
            $address = is_string($address) ? Str::lower(trim(substr($address, 0, 254))) : '';

            return [
                Limit::perMinute(12)->by('ip:'.hash('sha256', (string) $request->ip())),
                Limit::perMinute(5)->by('mail:'.hash('sha256', $address.'|'.(string) $request->ip())),
            ];
        });
        RateLimiter::for('biophlo-mfa', static function (Request $request): array {
            $id = $request->user('web')?->getAuthIdentifier() ?? $request->session()->get('biophlo.mfa.pending.user');

            return [
                Limit::perMinute(15)->by('ip:'.hash('sha256', (string) $request->ip())),
                Limit::perMinute(8)->by('factor:'.hash('sha256', (string) ($id ?? $request->ip()))),
            ];
        });

        VerifyEmail::createUrlUsing(static fn (User $user): string => app(AccountTokens::class)->verificationUrl($user));
    }
}
