<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';

if (in_array(trim((string) config_get('pay', 'dornapal_merchant_key')), ['', '0'], true)) {
    return;
}

$dornapalPending = $pdo->query("SELECT id_order, dec_not_confirmed FROM payment_report
    WHERE Payment_Method = 'dornapal' AND payment_Status = 'Unpaid'
      AND dec_not_confirmed IS NOT NULL AND dec_not_confirmed <> ''
      AND (at_updated IS NULL OR at_updated <= DATE_FORMAT(UTC_TIMESTAMP() - INTERVAL 4 MINUTE, '%Y/%m/%d %H:%i:%s'))
    ORDER BY at_updated, id LIMIT 30");
$dornapalDeadline = time() + 20;
while (time() < $dornapalDeadline && ($pending = $dornapalPending->fetch(PDO::FETCH_ASSOC))) {
    try {
        dornapalSettle($pending['dec_not_confirmed']);
    } catch (Throwable $error) {
        error_log("Dornapal verification failed for order {$pending['id_order']}: " . $error->getMessage());
    }
}
