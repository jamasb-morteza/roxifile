<?php

$proxies = array_values(array_filter(array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,::1')))));

foreach ($proxies as $proxy) {
    $parts = explode('/', $proxy);
    $address = $parts[0];
    $valid = filter_var($address, FILTER_VALIDATE_IP) !== false;
    $max = str_contains($address, ':') ? 128 : 32;
    if (! $valid || count($parts) > 2 || (count($parts) === 2
        && (! ctype_digit($parts[1]) || (int) $parts[1] < 1 || (int) $parts[1] > $max))) {
        throw new InvalidArgumentException('TRUSTED_PROXIES must contain explicit IP addresses or nonzero CIDR ranges.');
    }
}

return ['proxies' => $proxies];
