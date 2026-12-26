<?php
// Servers older than 1.8.0 collect the parked code here (POST state). Each code can be claimed once.
// Newer servers use api.php (action "exchange"), which also needs the server's signature.
// This endpoint works only while the shared "secret" is still set in config.php.
declare(strict_types=1);

define('GCB_RELAY', 1);
require __DIR__ . '/common.php';

relay_headers('application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo '{"status":"error","error":"method"}';
    exit;
}

$state = $_POST['state'] ?? null;
if (!relay_legacy_state_ok($state)) {
    http_response_code(400);
    echo '{"status":"error","error":"invalid_state"}';
    exit;
}

$data = relay_claim($state);
if ($data === null) {
    echo '{"status":"pending"}';
} elseif (isset($data['code'])) {
    echo json_encode(['status' => 'ok', 'code' => (string) $data['code']]);
} else {
    echo json_encode(['status' => 'error', 'error' => (string) ($data['error'] ?? 'unknown')]);
}
