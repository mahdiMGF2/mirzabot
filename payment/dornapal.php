<?php

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../vendor/autoload.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$authority = $_GET['authority'] ?? null;
$callbackStatus = $_GET['status'] ?? null;
$result = 'unknown';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !dornapalIdentifier($authority) || !is_string($callbackStatus)) {
    http_response_code(400);
} else {
    try {
        $payment = dornapalPayment($authority);
        if ($payment) {
            $result = $payment['dornapal_delivery_status'];
            if ($callbackStatus === 'OK' && $result === 'pending') {
                $result = dornapalSettle($authority);
            } elseif ($result === 'pending' && in_array($callbackStatus, ['EXPIRED', 'CANCELLED'], true)) {
                $result = 'incomplete';
            }
        } else {
            http_response_code(404);
        }
    } catch (Throwable $error) {
        error_log('Dornapal callback failed: ' . $error->getMessage());
        http_response_code(503);
        $result = 'unavailable';
    }
}

$title = match ($result) {
    'done' => $textbotlang['paymentGateway']['statusSuccess'],
    'pending', 'processing', 'unavailable' => $textbotlang['paymentGateway']['dornapalPending'],
    'review' => $textbotlang['paymentGateway']['dornapalReview'],
    default => $textbotlang['paymentGateway']['statusFailed'],
};

echo '<!doctype html><html dir="auto"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>'
    . '<main style="font-family:sans-serif;text-align:center;padding:3rem"><h1>'
    . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>';
if (!empty($payment)) {
    echo '<p>' . htmlspecialchars($textbotlang['paymentGateway']['invoiceTransactionNo'], ENT_QUOTES, 'UTF-8')
        . ' ' . htmlspecialchars($payment['dornapal_tracking_code'], ENT_QUOTES, 'UTF-8') . '</p>';
}
echo '</main></html>';
