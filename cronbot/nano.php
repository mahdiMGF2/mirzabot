<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../function.php';
require __DIR__ . '/../vendor/autoload.php';
// Nano (XNO) has no callback: read the admin's own account from a Nano node and settle each unpaid
// invoice whose exact amount arrived after the invoice was made.
$ManagePanel = new ManagePanel();
$setting = config_all('setting');
$paymentreports = config_get('topic', "paymentreport");
$textbotlang = languagechange();
$list_service = $pdo->prepare("SELECT * FROM payment_report WHERE payment_Status = 'Unpaid' AND Payment_Method = 'Nano' ORDER BY id DESC LIMIT 50");
$list_service->execute();
while ($Payment_report = $list_service->fetch(PDO::FETCH_ASSOC)) {
    $quote = json_decode((string) $Payment_report['dec_not_confirmed'], true);
    if (!is_array($quote) || empty($quote['address']) || empty($quote['raw']) || empty($quote['created']) || !empty($quote['hash'])) {
        continue;
    }
    try {
        $hash = nano_find_payment($quote['address'], (string) $quote['raw'], (int) $quote['created'] - 120, 'nano_rpc');
    } catch (Throwable $e) {
        error_log('nano: ' . $e->getMessage());
        break; // the node is unreachable; try again next minute
    }
    if ($hash === null || !claimPaymentPaid($Payment_report['id_order'])) {
        continue;
    }
    $quote['hash'] = $hash;
    update("payment_report", "dec_not_confirmed", json_encode($quote), "id_order", $Payment_report['id_order']);
    DirectPayment($Payment_report['id_order']);
    $pricecashback = config_get('pay', "chashbacknano");
    $Balance_id = select("user", "*", "id", $Payment_report['id_user'], "select");
    if ($pricecashback != "0" && $pricecashback !== null) {
        $result = ($Payment_report['price'] * $pricecashback) / 100;
        addBalance($Balance_id['id'], $result);
        sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['giftDepositIranpay'], $result), null, 'HTML');
    }
    $text_reportpayment = sprintf($textbotlang['Admin']['reportgroup']['newPaymentNano'], $Balance_id['username'], $Balance_id['id'], $Payment_report['price'], nano_raw_to_xno($quote['raw']), $hash);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $paymentreports,
            'text' => $text_reportpayment,
            'parse_mode' => "HTML"
        ]);
    }
}
