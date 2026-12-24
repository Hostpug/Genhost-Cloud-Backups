<?php
// Our cPanel servers collect the parked code here (POST state). Each code can be claimed once.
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
if (!relay_state_ok($state)) {
    http_response_code(400);
    echo '{"status":"error","error":"invalid_state"}';
    exit;
}

$file = relay_file($state);
// Rename first: if two requests race, only one gets the file.
$claimed = $file . '.' . bin2hex(random_bytes(6)) . '.claimed';
if (!is_file($file) || !@rename($file, $claimed)) {
    echo '{"status":"pending"}';
    exit;
}
$data = json_decode((string) file_get_contents($claimed), true);
@unlink($claimed);

if (!is_array($data) || (int) ($data['t'] ?? 0) < time() - 900) {
    echo '{"status":"error","error":"expired"}';
} elseif (isset($data['code'])) {
    echo json_encode(['status' => 'ok', 'code' => (string) $data['code']]);
} else {
    echo json_encode(['status' => 'error', 'error' => (string) ($data['error'] ?? 'unknown')]);
}
