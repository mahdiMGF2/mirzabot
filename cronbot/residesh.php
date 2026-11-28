<?php

// Residesh: confirm paid orders whose notice did not arrive (the seller never set the
// notice address in Residesh, or this server was down). Runs every minute and looks
// only at the last 24 hours of unpaid Residesh orders.

chdir(__DIR__);
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../function.php';
require __DIR__ . '/../vendor/autoload.php';

$ManagePanel = new ManagePanel();
$textbotlang = languagechange();

if (residesh_api_key() === null || residesh_endpoint() === null) {
    return;
}

$since = date('Y/m/d H:i:s', time() - 86400);
$stmt = $pdo->prepare(
    "SELECT * FROM payment_report WHERE payment_Status = 'Unpaid' AND Payment_Method = 'Residesh'"
    . " AND time >= :since AND dec_not_confirmed IS NOT NULL AND dec_not_confirmed <> '' ORDER BY time DESC LIMIT 30"
);
$stmt->execute([':since' => $since]);
while ($payment = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $result = residesh_settle($payment);
    if ($result === 'closed') {
        // Expired or cancelled at Residesh: stop asking about it.
        $close = $pdo->prepare("UPDATE payment_report SET payment_Status = 'expire' WHERE id_order = ? AND payment_Status = 'Unpaid'");
        $close->execute([$payment['id_order']]);
    }
}
