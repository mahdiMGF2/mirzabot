<?php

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

// Serves both the buyer's redirect and a server webhook. Nothing in the
// incoming request is trusted: it only says which order to look up, and the
// order is credited solely on the answer of /payments/verify.
$raw = (string) file_get_contents('php://input');
$body = json_decode($raw, true);
$body = is_array($body) ? $body : [];
$orderId = (string) ($_GET['order'] ?? $body['order_id'] ?? '');
// The gateway may append "?..." to a URL that already has a query string.
$orderId = preg_match('/^[a-f0-9]{10}/', $orderId, $m) ? $m[0] : '';
$paymentId = (string) ($body['payment_id'] ?? '');

// A webhook carries an "event" field; check its HMAC once a secret is set.
$isWebhook = isset($body['event']);
$secret = trim((string) getPaySettingValue('smartpanel_webhook_secret', ''));
if ($isWebhook && !in_array($secret, ['', '0'], true)) {
    $signature = (string) ($_SERVER['HTTP_X_SMARTPANEL_SIGNATURE'] ?? '');
    if (!hash_equals(hash_hmac('sha256', $raw, $secret), $signature)) {
        error_log('smartpanel: invalid webhook signature');
        http_response_code(403);
        exit('invalid signature');
    }
}

function smartpanel_finish(int $code, bool $ok, string $title): never
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<body style="font-family:Tahoma,sans-serif;text-align:center;padding:48px 20px">'
        . '<h2 style="color:' . ($ok ? '#2ecc71' : '#e74c3c') . '">'
        . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h2></body></html>';
    exit;
}

$failed = $textbotlang['paymentGateway']['statusFailed'];
$success = $textbotlang['paymentGateway']['statusSuccess'];

if ($orderId !== '') {
    $stmt = $pdo->prepare("SELECT * FROM payment_report WHERE id_order = ? AND Payment_Method = 'smartpanel' LIMIT 1");
    $stmt->execute([$orderId]);
} elseif ($paymentId !== '') {
    $stmt = $pdo->prepare("SELECT * FROM payment_report WHERE dec_not_confirmed = ? AND Payment_Method = 'smartpanel' LIMIT 1");
    $stmt->execute([$paymentId]);
} else {
    smartpanel_finish(400, false, $failed);
}
$payment = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$payment) {
    smartpanel_finish(404, false, $failed);
}
if ($payment['payment_Status'] === 'paid') {
    smartpanel_finish(200, true, $success);
}

$verify = smartpanelRequest('verify', ['payment_id' => $payment['dec_not_confirmed']]);
if (($verify['ok'] ?? false) !== true || ($verify['paid'] ?? false) !== true) {
    // A non-200 answer tells the gateway the webhook was not processed.
    smartpanel_finish($isWebhook ? 503 : 200, false, $failed);
}
$price = (int) $payment['price'];
if (isset($verify['amount_toman']) && (int) $verify['amount_toman'] < $price) {
    error_log("smartpanel: amount mismatch for {$payment['id_order']}");
    smartpanel_finish(200, false, $failed);
}

// One credit per order, even if redirect and webhook arrive together.
if (!claimPaymentPaid($payment['id_order'])) {
    smartpanel_finish(200, true, $success);
}

try {
    DirectPayment($payment['id_order'], __DIR__ . '/../images.jpg');
} catch (Throwable $e) {
    error_log("smartpanel: DirectPayment failed for {$payment['id_order']}: " . $e->getMessage());
    smartpanel_finish(500, false, $failed);
}

$buyer = select("user", "*", "id", $payment['id_user'], "select");
$cashback = (int) getPaySettingValue('chashbacksmartpanel', '0');
$reward = (int) ($price * $cashback / 100);
if ($buyer && $reward > 0) {
    addBalance($payment['id_user'], $reward);
    sendmessage($payment['id_user'], sprintf($textbotlang['paymentGateway']['giftReport'], $reward), null, 'HTML');
}

$setting = config_all('setting');
if (strlen((string) ($setting['Channel_Report'] ?? '')) > 0) {
    telegram('sendmessage', [
        'chat_id' => $setting['Channel_Report'],
        'message_thread_id' => config_get('topic', 'paymentreport'),
        'text' => sprintf($textbotlang['paymentGateway']['reportSmartPanel'], $payment['id_user'], $buyer['username'] ?? '', number_format($price), $payment['id_order']),
        'parse_mode' => "HTML",
    ]);
}
smartpanel_finish(200, true, $success);
