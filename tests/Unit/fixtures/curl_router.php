<?php

// Router for the PHP built-in server that CurlTransportTest starts on a free local port and stops itself.
// It answers like the API would, and reports what it received.

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$body = (string) file_get_contents('php://input');
$seen = [
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'accept' => $_SERVER['HTTP_ACCEPT'] ?? null,
    'userAgent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
    'contentType' => $_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? null),
    'bodyBase64' => base64_encode($body),
];

if (str_starts_with($path, '/redirect/')) {
    header('Location: http://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1') . '/ok/account', true, 302);
    echo 'moved';
    return true;
}
if (str_starts_with($path, '/slow/')) {
    usleep(1500000);
}
if (str_ends_with($path, '/limited/account')) {
    http_response_code(429);
    header('Retry-After: 1');
    header('Content-Type: application/json');
    echo '{"success":false,"error":{"code":"RATE_LIMIT_EXCEEDED","message":"slow down","action":"RETRY_LATER","retryable":true,"retry_after":1}}';
    return true;
}

header('Content-Type: application/json');
if (str_ends_with($path, '/account')) {
    echo json_encode(['success' => true, 'account' => ['email' => 'curl@x.test', 'wallet' => '7.250000'], 'seen' => $seen]);
    return true;
}
if (str_ends_with($path, '/player/validate')) {
    echo json_encode(['success' => true, 'data' => ['player_id' => '1', 'player_name' => 'P'], 'seen' => $seen]);
    return true;
}
http_response_code(404);
echo '{"success":false,"error":{"code":"NOT_HERE","message":"no route"}}';
return true;
