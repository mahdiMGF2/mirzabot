<?php
require_once __DIR__ . '/../config.php';

// Re-checks unpaid Smart Panel orders through the callback page, which verifies and delivers.
(static function (PDO $pdo, string $domain): void {
    date_default_timezone_set('Asia/Tehran');
    $stmt = $pdo->prepare("SELECT id_order FROM payment_report WHERE Payment_Method = 'smartpanel' AND payment_Status = 'Unpaid' AND time > ? ORDER BY RAND() LIMIT 10");
    $stmt->execute([date('Y/m/d H:i:s', time() - 7200)]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $orderId) {
        $curl = curl_init("https://$domain/payment/smartpanel.php?order=" . urlencode($orderId));
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 40]);
        if (curl_exec($curl) === false) {
            error_log("smartpanel cron: $orderId: " . curl_error($curl));
        }
    }
})($pdo, $domainhosts);
