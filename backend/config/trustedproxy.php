<?php

$proxies = array_values(array_filter(array_map(trim(...), explode(',', (string) env('TRUSTED_PROXY_IPS', '')))));
foreach ($proxies as $proxy) {
    [$ip, $prefix] = array_pad(explode('/', $proxy, 2), 2, null);
    $bits = str_contains($ip, ':') ? 128 : 32;
    if (filter_var($ip, FILTER_VALIDATE_IP) === false
        || ($prefix !== null && (! ctype_digit($prefix) || (int) $prefix < 1 || (int) $prefix > $bits))) {
        throw new LogicException('TRUSTED_PROXY_IPS must list specific IP addresses or CIDR ranges.');
    }
}

return ['proxies' => $proxies];
