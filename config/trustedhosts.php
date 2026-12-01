<?php

$trustedHosts = array_filter(array_map(
    'trim',
    explode(',', (string) env('TRUSTED_HOSTS', ''))
));

return [
    'hosts' => array_values($trustedHosts),
];
