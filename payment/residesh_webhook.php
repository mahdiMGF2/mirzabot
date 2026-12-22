<?php

// Residesh payment notice. Residesh POSTs here when an order is paid:
//   {"event":"order.paid","order_id":41,"ref":"<id_order>",...}
//   header X-Residesh-Signature = hex(HMAC-SHA256(api key, raw body))
// The notice only says which order to look at. residesh_settle() then asks Residesh
// for that order and checks status, ref and amount before anything is delivered.

ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels/Api/Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';
require __DIR__ . '/../vendor/autoload.php';

$ManagePanel = new ManagePanel();
$textbotlang = languagechange();

function residesh_webhook_respond(int $code, string $msg): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    residesh_webhook_respond(405, 'POST only');
}

$raw = file_get_contents('php://input');
if ($raw === false || $raw === '') {
    residesh_webhook_respond(400, 'empty body');
}

$key = residesh_api_key();
if ($key === null) {
    residesh_webhook_respond(500, 'not configured');
}

$provided = $_SERVER['HTTP_X_RESIDESH_SIGNATURE'] ?? ($_SERVER['HTTP_X_AUTOPAY_SIGNATURE'] ?? '');
if (!is_string($provided) || !hash_equals(hash_hmac('sha256', $raw, $key), strtolower(trim($provided)))) {
    error_log('residesh webhook: signature mismatch');
    residesh_webhook_respond(401, 'invalid signature');
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    residesh_webhook_respond(400, 'invalid json');
}
if (($data['event'] ?? '') !== 'order.paid') {
    residesh_webhook_respond(200, 'ignored');
}

$ref = trim((string) ($data['ref'] ?? ''));
if ($ref === '') {
    residesh_webhook_respond(400, 'missing ref');
}

$stmt = $pdo->prepare("SELECT * FROM payment_report WHERE id_order = ? AND Payment_Method = 'Residesh' LIMIT 1");
$stmt->execute([$ref]);
$payment = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$payment) {
    error_log("residesh webhook: unknown ref {$ref}");
    // 200, not 404: an order this bot does not know will never become known, and
    // Residesh would otherwise keep retrying it for hours.
    residesh_webhook_respond(200, 'unknown order');
}

$result = residesh_settle($payment);
if ($result === 'error') {
    // Not 2xx, so Residesh tries again later; the cron poll is a second way in.
    residesh_webhook_respond(502, 'could not confirm with Residesh');
}
residesh_webhook_respond(200, $result);
