<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';

$dornapalKey = trim((string) config_get('pay', 'dornapal_merchant_key'));
$dornapalMinute = intdiv(time(), 60);
if (in_array($dornapalKey, ['', '0'], true)
    || $dornapalMinute % 5 !== abs(crc32($dornapalKey . __DIR__)) % 5
    || time() < (int) config_get('pay', 'dornapal_retry_after', 0)) {
    return;
}

$tehranOffset = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->getOffset();
$dornapalPending = $pdo->prepare("SELECT id_order, dec_not_confirmed FROM (
    SELECT id, id_order, dec_not_confirmed, at_updated,
        TIMESTAMPADD(SECOND, ?, STR_TO_DATE(time, '%Y/%m/%d %H:%i:%s')) AS created_utc
    FROM payment_report
    WHERE Payment_Method = 'dornapal' AND payment_Status = 'Unpaid'
      AND dec_not_confirmed IS NOT NULL AND dec_not_confirmed <> ''
) AS pending
WHERE created_utc <= UTC_TIMESTAMP() - INTERVAL 10 MINUTE
  AND (at_updated IS NULL OR at_updated < DATE_FORMAT(TIMESTAMPADD(MINUTE,
      CASE
          WHEN created_utc <= UTC_TIMESTAMP() - INTERVAL 75 MINUTE THEN 75
          WHEN created_utc <= UTC_TIMESTAMP() - INTERVAL 60 MINUTE THEN 60
          WHEN created_utc <= UTC_TIMESTAMP() - INTERVAL 40 MINUTE THEN 40
          WHEN created_utc <= UTC_TIMESTAMP() - INTERVAL 20 MINUTE THEN 20
          ELSE 10
      END, created_utc), '%Y/%m/%d %H:%i:%s'))
ORDER BY COALESCE(at_updated, DATE_FORMAT(created_utc, '%Y/%m/%d %H:%i:%s')), id LIMIT 5");
$dornapalPending->execute([-$tehranOffset]);
$dornapalBatch = $dornapalPending->fetchAll(PDO::FETCH_ASSOC);
if (!$dornapalBatch) {
    return;
}

$dornapalSlot = $pdo->prepare("INSERT INTO config (scope, name, value) VALUES ('pay', 'dornapal_cron_minute', ?)
    ON DUPLICATE KEY UPDATE value = GREATEST(CAST(value AS UNSIGNED), ?)");
$dornapalSlot->execute([$dornapalMinute, $dornapalMinute]);
if (!$dornapalSlot->rowCount()) {
    return;
}

require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';

$dornapalDeadline = time() + 20;
foreach ($dornapalBatch as $position => $pending) {
    usleep($position === 0 ? random_int(0, 3000000) : random_int(1000000, 1500000));
    if (time() >= $dornapalDeadline) {
        break;
    }
    try {
        if (dornapalSettle($pending['dec_not_confirmed']) === 'unavailable') {
            break;
        }
    } catch (Throwable $error) {
        error_log("Dornapal verification failed for order {$pending['id_order']}: " . $error->getMessage());
    }
}
