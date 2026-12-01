<?php

$trustedProxies = array_filter(array_map(
    'trim',
    explode(',', (string) env('TRUSTED_PROXIES', ''))
));

return [
    'proxies' => array_values($trustedProxies),
];
