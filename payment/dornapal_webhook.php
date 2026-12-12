<?php

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';

function dornapalWebhookRespond(int $code, string $status): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => $status]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    dornapalWebhookRespond(405, 'method_not_allowed');
}

$secret = trim((string) config_get('pay', 'dornapal_webhook_secret'));
if ($secret === '' || $secret === '0') {
    dornapalWebhookRespond(503, 'not_configured');
}

$raw = file_get_contents('php://input', false, null, 0, 65537);
if ($raw === false || $raw === '' || strlen($raw) > 65536) {
    dornapalWebhookRespond(400, 'invalid_body');
}

$event = dornapalWebhookEvent(
    $raw,
    $_SERVER['HTTP_X_DORNAPAL_TIMESTAMP'] ?? '',
    $_SERVER['HTTP_X_DORNAPAL_SIGNATURE'] ?? '',
    $_SERVER['HTTP_X_DORNAPAL_EVENT_ID'] ?? '',
    $secret,
    time()
);
if ($event === null) {
    dornapalWebhookRespond(400, 'invalid_event');
}

require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../panels.php';

try {
    $result = dornapalSettle($event['payment']['authority'], strtolower($event['eventId']));
    if (in_array($result, ['done', 'processing', 'review'], true)) {
        $fingerprint = dornapalWebhookFingerprint();
        if ($fingerprint !== null && $fingerprint !== config_get('pay', 'dornapal_verified_webhook')) {
            config_set('pay', 'dornapal_verified_webhook', $fingerprint);
        }
    }
} catch (Throwable $error) {
    error_log('Dornapal webhook failed: ' . $error->getMessage());
    dornapalWebhookRespond(503, 'retry');
}

$code = match ($result) {
    'done', 'review' => 200,
    'unknown' => 404,
    'mismatch' => 422,
    default => 503,
};
dornapalWebhookRespond($code, $result);
