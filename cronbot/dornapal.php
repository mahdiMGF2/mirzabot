<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';

$stmt = $pdo->prepare("SELECT id, dec_not_confirmed FROM payment_report WHERE Payment_Method = 'dornapal' AND payment_Status = 'Unpaid' AND time <= ? AND (time >= ? OR at_updated IS NULL) ORDER BY at_updated, id LIMIT 30");
$stmt->execute([date('Y/m/d H:i:s', time() - 600), date('Y/m/d H:i:s', time() - 5400)]);
$dornapalPending = $stmt->fetchAll(PDO::FETCH_ASSOC);
if (!$dornapalPending) {
    return;
}

require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';

$markChecked = $pdo->prepare("UPDATE payment_report SET at_updated = ? WHERE id = ?");
foreach ($dornapalPending as $pending) {
    $markChecked->execute([date('Y/m/d H:i:s'), $pending['id']]);
    if (dornapalSettle($pending['dec_not_confirmed'], true) === 'unavailable') {
        break;
    }
}
