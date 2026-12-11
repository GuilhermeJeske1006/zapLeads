<?php

/** Run outside the application host. No Laravel bootstrap or credentials in stdout. */
$url = getenv('OPERATIONS_HEALTH_URL') ?: '';
$token = getenv('OPERATIONS_HEALTH_TOKEN') ?: '';
if (! str_starts_with($url, 'https://') || $token === '' || preg_match('/[\r\n]/', $token)) {
    fwrite(STDERR, "Configure HTTPS OPERATIONS_HEALTH_URL and OPERATIONS_HEALTH_TOKEN.\n");
    exit(2);
}
$context = stream_context_create(['http' => [
    'header' => "Authorization: Bearer {$token}\r\nAccept: application/json\r\n",
    'timeout' => 15,
    'ignore_errors' => true,
    'follow_location' => 0,
]]);
$body = @file_get_contents($url, false, $context);
$data = $body === false ? null : json_decode($body, true);
if (($data['healthy'] ?? false) !== true) {
    fwrite(STDERR, "ZapLeads operational health check failed.\n");
    exit(1);
}
fwrite(STDOUT, "ZapLeads operational health check passed.\n");
