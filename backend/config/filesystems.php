<?php

$local = in_array(env('APP_ENV', 'production'), ['local', 'testing'], true);
$driver = env('BIOPHLO_MEDIA_DRIVER', $local ? 'local' : 's3');
if (! in_array($driver, ['local', 's3'], true)) {
    throw new LogicException('BIOPHLO_MEDIA_DRIVER must be local or s3.');
}
$endpoint = env('BIOPHLO_S3_ENDPOINT');
if (! $local && $driver === 's3' && is_string($endpoint) && $endpoint !== '' && ! str_starts_with($endpoint, 'https://')) {
    throw new LogicException('The production storage endpoint must use HTTPS.');
}
$s3 = [
    'driver' => 's3',
    'key' => env('BIOPHLO_S3_KEY'),
    'secret' => env('BIOPHLO_S3_SECRET'),
    'region' => env('BIOPHLO_S3_REGION', 'us-east-1'),
    'endpoint' => $endpoint,
    'use_path_style_endpoint' => (bool) env('BIOPHLO_S3_PATH_STYLE', true),
    'http' => ['connect_timeout' => 4, 'timeout' => 18],
    'retries' => 1,
    'throw' => true,
];
$disks = [];
foreach (['private', 'public', 'quarantine'] as $purpose) {
    $disks['biophlo-'.$purpose] = $driver === 's3'
        ? $s3 + ['bucket' => env('BIOPHLO_S3_'.strtoupper($purpose).'_BUCKET')]
        : ['driver' => 'local', 'root' => storage_path('app/media/'.$purpose), 'throw' => true];
}

return [
    'default' => 'biophlo-private',
    'disks' => $disks,
];
