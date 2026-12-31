<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
$textbotlang = languagechange();
class ServiceMonitor
{
    private $Panel;
    private $pdo;
    private $setting;
    private $reportCron;
    private $text_Purchased_services;
    private $status_cron;
    const SECONDS_PER_DAY = 86400;
    private $textBotLang;

    public function __construct()
    {
        global $pdo;
        $this->pdo = $pdo;
        $this->Panel = new ManagePanel();
        $this->reportCron = config_get('topic', "reportcron");
        $this->setting = config_all('setting');
        $this->status_cron = json_decode($this->setting['cron_status'], true);
        $this->textBotLang = languagechange(dirname(__DIR__));
        $this->text_Purchased_services = $this->textBotLang['textbot']['purchasedServices'] ?? '';
    }

    public function RunNotifactions()
    {
        $invoices = $this->getActiveInvoices();
        if ($invoices == false)
            return;
        $stmtCron = $this->pdo->prepare("UPDATE invoice SET time_cron = ? WHERE id_invoice = ?");
        if (!empty($this->status_cron['idle'])) {
            try {
                idle_notice_preload(array_map(fn($row) => 'inv:' . $row['id_invoice'], $invoices));
            } catch (Throwable $e) {
                error_log('idle notice preload: ' . $e->getMessage());
            }
        }
        foreach ($invoices as $invoice) {
            if ($invoice['time_cron'] != null && (time() - $invoice['time_cron']) < 1600)
                continue;
            $stmtCron->execute([time(), $invoice['id_invoice']]);
            clearSelectCache('invoice');
            $check_send = json_decode($invoice['notifctions'], true);
            $data = $this->processInvoice($invoice);
            if (!is_array($data))
                continue;
            $result = false;
            if (!$check_send['volume']) {
                if ($this->status_cron['volume'])
                    $result = $this->checkVolumeThreshold($data['invoice'], $data['user'], $data['userData'], $invoice['username']);
            }
            if ($result)
                $data['invoice'] = select("invoice", "*", "id_invoice", $invoice['id_invoice']);
            if (!$check_send['time']) {
                if ($this->status_cron['day'])
                    $this->checkTimeExpiration($data['invoice'], $data['user'], $data['userData'], $invoice['username']);
            }
            if ($this->status_cron['remove'])
                $this->shouldRemoveService($data['invoice'], $data['user'], $data['userData'], $invoice['username']);
            if ($this->status_cron['remove_volume'])
                $this->shouldRemoveServiceـvolume($data['invoice'], $data['user'], $data['userData'], $invoice['username']);
            if ($data['panel']['inboundstatus'] == "oninbounddisable" && $data['panel']['type'] == "marzban" && $data['panel']['version_panel'] != "1")
                $this->active_inbound_expire($data['invoice'], $data['userData'], $data['panel']);
            if (!empty($this->status_cron['idle'])) {
                try {
                    $this->checkIdle($data['invoice'], $data['user'], $data['userData'], $invoice['username']);
                } catch (Throwable $e) {
                    error_log('idle notice: ' . $e->getMessage());
                }
            }
        }
        if (!empty($this->status_cron['idle'])) {
            try {
                idle_notice_cleanup();
            } catch (Throwable $e) {
                error_log('idle notice cleanup: ' . $e->getMessage());
            }
        }
        if ($this->idleSent > 0) {
            $this->sendReportNotification(sprintf($this->textBotLang['users']['notify']['idleReport'], $this->idleSent) . "\n\n" . implode("\n", array_slice($this->idleLines, 0, 40)));
            $this->idleSent = 0;
            $this->idleLines = [];
        }
    }


    private function getActiveInvoices()
    {
        $time_hours = time() - 3600;
        $QUERY = "SELECT * FROM invoice WHERE (Status = 'active' OR Status = 'end_of_time' OR Status = 'end_of_volume' OR Status = 'sendedwarn' OR Status = 'send_on_hold') AND name_product != :testName AND (time_cron <= :timeHours OR time_cron IS NULL) ORDER BY time_cron  LIMIT 30";
        $stmt = $this->pdo->prepare($QUERY);
        $stmt->execute([':testName' => $this->textBotLang['common']['labels']['testServiceName'], ':timeHours' => $time_hours]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function processInvoice($invoice)
    {
        $username = $invoice['username'];

        // Get panel information
        $panelInfo = select("marzban_panel", "*", "name_panel", $invoice['Service_location'], "select");
        if (!$panelInfo)
            return false;

        if ($panelInfo['status'] == "disabled")
            return false;
        // Get user information
        $user = select("user", "*", "id", $invoice['id_user'], "select");
        if ($user == false)
            return false;

        // Get username data from panel
        $userData = $this->Panel->DataUser($invoice['Service_location'], $username);
        if (!$userData || $userData['status'] == "Unsuccessful")
            return;
        return [
            'invoice' => $invoice,
            'panel' => $panelInfo,
            'user' => $user,
            'userData' => $userData
        ];
    }

    private function checkVolumeThreshold($invoice, $user, $userData, $username)
    {
        $remainingVolume = $userData['data_limit'] - $userData['used_traffic'];
        $volumeWarningThreshold = $this->setting['volumewarn'] * pow(1024, 3);
        $isVolumeWarning = $remainingVolume <= $volumeWarningThreshold && $remainingVolume > 0 && in_array($userData['status'], ['active', 'Unknown']);

        if ($isVolumeWarning) {
            $formattedVolume = formatBytes($remainingVolume);
            $message = $this->textBotLang['users']['notify']['greeting'] .
                sprintf($this->textBotLang['users']['notify']['volumeRemaining'], $username, $formattedVolume) .
                sprintf($this->textBotLang['users']['notify']['volumeActionHint'], $this->text_Purchased_services);
            $reportMessage = $this->textBotLang['users']['notify']['volumeTitle'] .
                sprintf($this->textBotLang['users']['notify']['serviceUsername'], $username) .
                sprintf($this->textBotLang['users']['notify']['serviceStatus'], $userData['status']) .
                sprintf($this->textBotLang['users']['notify']['remainingVolume'], $formattedVolume);
            $this->send_notifactions($invoice, $user, $message, true, $invoice['bottype']);
            $this->sendReportNotification($reportMessage);
            $this->updateInvoiceStatus("volume", $invoice);
            return true;
        }
    }
    private function shouldRemoveService($invoice, $user, $userData, $username)
    {
        if (!in_array($userData['status'], ['limited', 'expired']))
            return false;
        if (empty($userData['expire']))
            return false;
        $timeService = $userData['expire'] - time();
        $daysRemaining = intval($timeService / 86400);
        $removalThreshold = intval("-" . $this->setting['removedayc']);
        $result = $daysRemaining <= $removalThreshold;
        $statusText = [
            'active' => $this->textBotLang['users']['status']['active'],
            'limited' => $this->textBotLang['users']['status']['limited'],
            'disabled' => $this->textBotLang['users']['status']['disabled'],
            'expired' => $this->textBotLang['users']['status']['expired'],
            'on_hold' => $this->textBotLang['users']['status']['on_hold'],
            'Unknown' => $this->textBotLang['users']['status']['unknown']
        ][$userData['status']];
        $remainingVolume = formatBytes($userData['data_limit'] - $userData['used_traffic']);
        if ($result) {
            update("invoice", "status", "removeTime", "username", $username);
            $this->Panel->RemoveUser($invoice['Service_location'], $username);
            $message = sprintf($this->textBotLang['users']['notify']['serviceDeleted'], $invoice['username']);
            $reportMessage = sprintf($this->textBotLang['users']['notify']['deleteInfo'], $invoice['username'], $statusText, $daysRemaining, $remainingVolume);
            $this->send_notifactions($invoice, $user, $message, false, $invoice['bottype']);
            $this->sendReportNotification($reportMessage);
        }
    }
    private function shouldRemoveServiceـvolume($invoice, $user, $userData, $username)
    {
        if (!in_array($userData['status'], ['limited', 'expired']))
            return false;
        $panel = select("marzban_panel", "*", "name_panel", $invoice['Service_location'], "select");
        if (!in_array($panel['type'], ["marzban", "x-ui_single"]))
            return;
        if (($userData['data_limit_reset'] ?? null) != "no_reset")
            return;
        if ($userData['status'] == "Unsuccessful")
            return;
        if (in_array($userData['status'], ['Unknown', 'active', 'on_hold', 'disabled', 'expired']))
            return;
        if (empty($userData['online_at']) or $userData['online_at'] == null) {
            $timelastconect = 0;
        } else {
            $time = strtotime($userData['online_at']);
            if ($time === false)
                return;
            $timelastconect = (time() - $time) / 86400;
        }
        if ($timelastconect == 0)
            return;
        $timeService = $userData['expire'] - time();
        $daysRemaining = intval($timeService / 86400);
        $removalThreshold = intval($this->setting['cronvolumere']);
        $result = $timelastconect >= $removalThreshold;
        $statusText = [
            'active' => $this->textBotLang['users']['status']['active'],
            'limited' => $this->textBotLang['users']['status']['limited'],
            'disabled' => $this->textBotLang['users']['status']['disabled'],
            'expired' => $this->textBotLang['users']['status']['expired'],
            'on_hold' => $this->textBotLang['users']['status']['on_hold'],
            'Unknown' => $this->textBotLang['users']['status']['unknown']
        ][$userData['status']];
        $remainingVolume = formatBytes($userData['data_limit'] - $userData['used_traffic']);
        if ($result) {
            update("invoice", "status", "removevolume", "username", $username);
            $this->Panel->RemoveUser($invoice['Service_location'], $username);
            $message = sprintf($this->textBotLang['users']['notify']['serviceDeleted2'], $username);
            $reportMessage = sprintf($this->textBotLang['users']['notify']['volumeDeleteInfo'], $username, $statusText, $daysRemaining, $remainingVolume, $userData['online_at']);
            $this->send_notifactions($invoice, $user, $message, false, $invoice['bottype']);
            $this->sendReportNotification($reportMessage);
        }
    }
    private function active_inbound_expire($invoice, $userData, $panel_info)
    {
        if ($invoice['uuid'] != null || $userData['data_limit_reset'] != "no_reset" || !in_array($userData['status'], ['expired', 'limited']))
            return;
        $inbound = explode("*", $panel_info['inbound_deactive']);
        $proxies = [];
        $proxies[$inbound[0]] = new stdClass();
        ;
        $inbounds[$inbound[0]][] = $inbound[1];
        $configs = array(
            "proxies" => $proxies,
            "inbounds" => $inbounds
        );
        $modify = $this->Panel->Modifyuser($invoice['username'], $panel_info['name_panel'], $configs);
        if (!empty($modify['status']))
            update("invoice", "uuid", json_encode($userData['uuid']), "id_invoice", $invoice['id_invoice']);
    }
    private function checkTimeExpiration($invoice, $user, $userData, $username)
    {
        $validStatuses = ['expired', 'on_hold', 'limited'];
        if (in_array($userData['status'], $validStatuses))
            return;
        $timeRemaining = $userData['expire'] - time();
        $daysRemaining = intval($timeRemaining / self::SECONDS_PER_DAY);
        $warningThreshold = intval($this->setting['daywarn']) * self::SECONDS_PER_DAY;

        $isTimeWarning = $timeRemaining <= $warningThreshold && $timeRemaining > 0;

        if ($isTimeWarning) {
            $message = $this->textBotLang['users']['notify']['greeting2'] .
                sprintf($this->textBotLang['users']['notify']['timeRemaining'], $username, $daysRemaining) .
                sprintf($this->textBotLang['users']['notify']['timeActionHint'], $this->text_Purchased_services) .
                $this->textBotLang['users']['notify']['thanks'];
            $reportMessage = $this->textBotLang['users']['notify']['timeTitle'] .
                sprintf($this->textBotLang['users']['notify']['serviceUsername2'], $invoice['username']) .
                sprintf($this->textBotLang['users']['notify']['serviceStatus2'], $userData['status']) .
                sprintf($this->textBotLang['users']['notify']['remainingDays'], $daysRemaining);
            $this->send_notifactions($invoice, $user, $message, true, $invoice['bottype']);
            $this->sendReportNotification($reportMessage);
            $this->updateInvoiceStatus("time", $invoice);
            return true;
        }
    }

    private const IDLE_MAX_PER_RUN = 30;
    private int $idleSent = 0;
    private array $idleLines = [];

    private function checkIdle($invoice, $user, $userData, $username)
    {
        if (intval($user['status_cron'] ?? 1) == 0)
            return;
        $key = 'inv:' . $invoice['id_invoice'];
        if (($userData['status'] ?? '') != 'active' || (!empty($userData['expire']) && $userData['expire'] < time())) {
            idle_notice_restart($key, (int) ($userData['used_traffic'] ?? 0));
            return;
        }
        if (!isset($userData['used_traffic']))
            return;
        $online = $userData['online_at'] ?? null;
        $onlineTs = null;
        if ($online === 'online') {
            $onlineTs = time();
        } elseif (is_string($online) && preg_match('/^\d{4}[-\/]\d{2}[-\/]\d{2}/', $online)) {
            $parsed = strtotime(str_replace('/', '-', $online));
            $onlineTs = $parsed !== false ? min($parsed, time()) : null;
        }
        $idleDays = idle_notice_due($key, (int) $userData['used_traffic'], $onlineTs);
        if ($idleDays === null || $this->idleSent >= self::IDLE_MAX_PER_RUN)
            return;
        $message = idle_notice_text($this->textBotLang, $username, $idleDays, empty($invoice['bottype']));
        $result = $this->send_notifactions($invoice, $user, $message, false, $invoice['bottype']);
        $delivered = !empty($result['ok']);
        if ($delivered || in_array($result['error_code'] ?? 0, [400, 403]))
            idle_notice_mark_sent($key);
        if (!$delivered)
            return;
        $this->idleSent++;
        $who = !empty($user['username']) && $user['username'] != 'none' ? '@' . $user['username'] : '';
        $this->idleLines[] = '• <code>' . htmlspecialchars((string) $username) . '</code> | ' . ($user['id'] ?? '') . ($who !== '' ? ' ' . htmlspecialchars($who) : '') . ' | ' . $idleDays . 'd';
    }

    private function send_notifactions($invoice, $status_cron_user, $message, $keyboard_active, $bot_token)
    {
        if (is_array($status_cron_user)) {
            $status_cron_user = $status_cron_user['status_cron'] ?? 1;
        }
        if (intval($status_cron_user) == 0)
            return;
        $keyboard = $this->createExtendServiceKeyboard($invoice['id_invoice']);
        $keyboard = $keyboard_active ? $keyboard : null;
        return sendmessage($invoice['id_user'], $message, $keyboard, 'HTML', $bot_token);
    }

    public function createExtendServiceKeyboard($invoiceId)
    {
        return json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $this->textBotLang['keyboard']['renewService'], 'callback_data' => 'extend_' . $invoiceId],
                ],
            ]
        ]);
    }

    private function sendReportNotification($reportMessage)
    {
        if (empty($this->setting['Channel_Report']))
            return;


        telegram('sendmessage', [
            'chat_id' => $this->setting['Channel_Report'],
            'message_thread_id' => $this->reportCron,
            'text' => $reportMessage,
            'parse_mode' => "HTML"
        ]);
    }

    private function updateInvoiceStatus($type, $invoice)
    {
        $data = json_decode($invoice['notifctions'], true);
        $data[$type] = true;
        $data = json_encode($data);
        update("invoice", "notifctions", $data, "id_invoice", $invoice['id_invoice']);
    }
}

// Execute the volume monitoring
$volumeMonitor = new ServiceMonitor();
$volumeMonitor->RunNotifactions();
