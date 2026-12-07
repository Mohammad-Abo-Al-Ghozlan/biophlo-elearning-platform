<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$secret = getenv('BIOPHLO_BROWSER_FIXTURE_PASSWORD');
if (PHP_SAPI !== 'cli' || getenv('BIOPHLO_DISPOSABLE_BROWSER_DB') !== '1' || ! $app->environment('local')
    || Config::string('database.connections.pgsql_migrations.host') !== '127.0.0.1'
    || Config::string('database.connections.pgsql_migrations.database') !== 'biophlo_dev'
    || ! is_string($secret) || strlen($secret) !== 48) {
    fwrite(STDERR, "Fixture setup requires the disposable local browser lab.\n");
    exit(2);
}

$db = DB::connection('pgsql_migrations');
$updated = $db->table('biophlo.users')->where('status', 'active')->whereNotNull('email_verified_at')
    ->whereIn('email', ['publisher@biophlo.example.test', 'learner-a@biophlo.example.test', 'learner-b@biophlo.example.test'])
    ->update(['password' => Hash::make($secret)]);
if ($updated !== 3) {
    fwrite(STDERR, "Could not initialize the synthetic browser fixtures.\n");
    exit(1);
}
