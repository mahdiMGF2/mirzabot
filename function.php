<?php
require_once 'vendor/autoload.php';
require 'config.php';
ini_set('error_log', 'error_log');

const MIN_PHP_VERSION = PHP_VERSION_ID >= 80500 ? '8.5.12' : '8.4.27';

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\PngWriter;

#-----------shell helper utilities------------#
function assertSqlIdentifier($name, $allowFieldExpr = false)
{
    if ($name === null) {
        return;
    }
    // Identifiers (table/column names) cannot be bound as parameters, so they
    // are validated against a strict allow-list to prevent SQL injection.
    $pattern = $allowFieldExpr ? '/^[\p{L}\p{N}_*,()\s.`]+$/u' : '/^[\p{L}\p{N}_.`]+$/u';
    if (!preg_match($pattern, (string) $name)) {
        error_log('Blocked unsafe SQL identifier: ' . $name);
        throw new InvalidArgumentException('Invalid SQL identifier');
    }
}
function isShellExecAvailable()
{
    static $isAvailable;

    if ($isAvailable !== null) {
        return $isAvailable;
    }

    if (!function_exists('shell_exec')) {
        $isAvailable = false;
        return $isAvailable;
    }

    $disabledFunctions = ini_get('disable_functions');
    if (!empty($disabledFunctions) && stripos($disabledFunctions, 'shell_exec') !== false) {
        $isAvailable = false;
        return $isAvailable;
    }

    $isAvailable = true;
    return $isAvailable;
}

function isExecAvailable()
{
    static $isAvailable;

    if ($isAvailable !== null) {
        return $isAvailable;
    }

    if (!function_exists('exec')) {
        $isAvailable = false;
        return $isAvailable;
    }

    $disabledFunctions = ini_get('disable_functions');
    if (!empty($disabledFunctions) && preg_match('/(^|,)\s*exec\s*(,|$)/i', $disabledFunctions)) {
        $isAvailable = false;
        return $isAvailable;
    }

    $isAvailable = true;
    return $isAvailable;
}

function getCrontabBinary()
{
    static $resolvedPath;

    if ($resolvedPath !== null) {
        return $resolvedPath ?: null;
    }

    $candidateDirectories = [
        '/usr/local/bin',
        '/usr/bin',
        '/bin',
        '/usr/sbin',
        '/sbin',
    ];

    foreach ($candidateDirectories as $directory) {
        $executablePath = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'crontab';
        if (@is_file($executablePath) && @is_executable($executablePath)) {
            $resolvedPath = $executablePath;
            return $resolvedPath;
        }
    }

    $knownPaths = ['/usr/bin/crontab', '/usr/sbin/crontab', '/bin/crontab'];
    if (isShellExecAvailable()) {
        $whichOutput = @shell_exec('command -v crontab 2>/dev/null');
        if (is_string($whichOutput)) {
            $whichOutput = trim($whichOutput);
            if ($whichOutput !== '') {
                $resolvedPath = $whichOutput;
                return $resolvedPath;
            }
        }
        foreach ($knownPaths as $knownPath) {
            $probe = @shell_exec('test -x ' . escapeshellarg($knownPath) . ' && printf %s ' . escapeshellarg($knownPath));
            if (is_string($probe) && trim($probe) === $knownPath) {
                $resolvedPath = $knownPath;
                return $resolvedPath;
            }
        }
    }

    $resolvedPath = '';
    error_log('Unable to locate the crontab executable on this system.');

    return null;
}

function runShellCommand($command)
{
    if (!isShellExecAvailable()) {
        error_log('shell_exec is not available; unable to run command: ' . $command);
        return null;
    }

    if (getenv('PATH') === false || trim((string) getenv('PATH')) === '') {
        putenv('PATH=/usr/local/bin:/usr/bin:/bin');
    }

    return shell_exec($command);
}

function deleteDirectory($directory)
{
    if (!file_exists($directory)) {
        return true;
    }

    if (!is_dir($directory)) {
        return @unlink($directory);
    }

    $items = scandir($directory);
    if ($items === false) {
        return false;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $directory . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            if (!deleteDirectory($path)) {
                return false;
            }
        } else {
            if (!@unlink($path)) {
                return false;
            }
        }
    }

    return @rmdir($directory);
}

function ensureTableUtf8mb4($table)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare('SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        $currentCollation = $stmt->fetchColumn();

        if ($currentCollation === false) {
            error_log("Failed to detect current collation for table {$table}");
            return false;
        }

        if (stripos((string) $currentCollation, 'utf8mb4') === 0) {
            return true;
        }

        $pdo->exec("ALTER TABLE `{$table}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        return true;
    } catch (PDOException $e) {
        error_log('Failed to convert table to utf8mb4: ' . $e->getMessage());
        return false;
    }
}

function ensureCardNumberTableSupportsUnicode()
{
    global $pdo;

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        return;
    }

    try {
        $pdo->exec("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'");

        $createQuery = "CREATE TABLE IF NOT EXISTS card_number (" .
            "cardnumber varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PRIMARY KEY," .
            "namecard varchar(1000) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL" .
            ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $pdo->exec($createQuery);

        ensureTableUtf8mb4('card_number');

        $columnInfo = $pdo->query("SHOW FULL COLUMNS FROM card_number WHERE Field IN ('cardnumber', 'namecard')");
        if ($columnInfo instanceof PDOStatement) {
            while ($column = $columnInfo->fetch(PDO::FETCH_ASSOC)) {
                $collation = $column['Collation'] ?? '';
                if (!is_string($collation) || stripos($collation, 'utf8mb4') === false) {
                    $field = $column['Field'];
                    $type = $field === 'cardnumber' ? 'varchar(500)' : 'varchar(1000)';
                    $alter = sprintf(
                        "ALTER TABLE card_number MODIFY %s %s CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci%s",
                        $field,
                        $type,
                        $field === 'cardnumber' ? ' PRIMARY KEY' : ' NOT NULL'
                    );
                    $pdo->exec($alter);
                }
            }
        }
    } catch (\Throwable $e) {
        error_log('Unexpected error while ensuring card_number utf8mb4 compatibility: ' . $e->getMessage());
    }
}

function normaliseUpdateValue($value)
{
    if (is_array($value) || is_object($value)) {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    return $value;
}

function copyDirectoryContents($source, $destination)
{
    if (!is_dir($source)) {
        return false;
    }

    if (!is_dir($destination) && !mkdir($destination, 0777, true) && !is_dir($destination)) {
        return false;
    }

    $items = scandir($source);
    if ($items === false) {
        return false;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $sourcePath = $source . DIRECTORY_SEPARATOR . $item;
        $destinationPath = $destination . DIRECTORY_SEPARATOR . $item;

        if (is_dir($sourcePath)) {
            if (!copyDirectoryContents($sourcePath, $destinationPath)) {
                return false;
            }
        } else {
            if (!@copy($sourcePath, $destinationPath)) {
                return false;
            }
        }
    }

    return true;
}

#-----------function------------#
function syncReportTopics($chatId, $textbotlang)
{
    $topicNames = [
        'buyreport' => $textbotlang['Admin']['report']['btnPurchaseReports'],
        'otherservice' => $textbotlang['Admin']['report']['btnServicePurchase'],
        'reporttest' => $textbotlang['Admin']['report']['btnTestAccount'],
        'otherreport' => $textbotlang['Admin']['report']['btnOther'],
        'errorreport' => $textbotlang['Admin']['report']['btnErrors'],
        'paymentreport' => $textbotlang['Admin']['report']['btnFinancial'],
        'porsantreport' => $textbotlang['Admin']['affiliates']['titleTopic'],
        'reportnight' => $textbotlang['Admin']['report']['reportNight'],
        'reportcron' => $textbotlang['Admin']['report']['reportCron'],
        'backupfile' => $textbotlang['Admin']['report']['btnBackup'],
    ];
    foreach ($topicNames as $report => $name) {
        $topicId = intval(config_get('topic', $report) ?? 0);
        if ($topicId > 0) {
            $editTopic = telegram('editForumTopic', ['chat_id' => $chatId, 'message_thread_id' => $topicId, 'name' => $name]);
            if ($editTopic['ok'] || str_contains($editTopic['description'] ?? '', 'TOPIC_NOT_MODIFIED')) {
                continue;
            }
        }
        $createForumTopic = telegram('createForumTopic', ['chat_id' => $chatId, 'name' => $name]);
        if (!$createForumTopic['ok']) {
            return false;
        }
        config_set('topic', $report, $createForumTopic['result']['message_thread_id']);
    }
    return true;
}
function step($step, $from_id)
{
    global $pdo;
    $stmt = $pdo->prepare('UPDATE user SET step = ? WHERE id = ?');
    $stmt->execute([$step, $from_id]);
    clearSelectCache('user');
}
function determineColumnTypeFromValue($value)
{
    if (is_bool($value)) {
        return 'TINYINT(1)';
    }

    if (is_int($value)) {
        return 'INT(11)';
    }

    if (is_float($value)) {
        return 'DOUBLE';
    }

    if ($value === null) {
        return 'VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }

    if (is_string($value)) {
        if (function_exists('mb_strlen')) {
            $length = mb_strlen($value, 'UTF-8');
        } else {
            $length = strlen($value);
        }

        if ($length <= 191) {
            return 'VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
        }

        if ($length <= 500) {
            return 'VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
        }

        return 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }

    return 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
}
function ensureColumnExistsForUpdate($tableName, $fieldName, $valueSample = null)
{
    global $pdo;

    static $knownColumns = [];
    $columnKey = $tableName . '.' . $fieldName;
    if (isset($knownColumns[$columnKey])) {
        return;
    }

    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $stmt->execute([$tableName, $fieldName]);
        if ((int) $stmt->fetchColumn() > 0) {
            $knownColumns[$columnKey] = true;
            return;
        }

        $datatype = determineColumnTypeFromValue($valueSample);

        $defaultValue = null;
        if (is_bool($valueSample)) {
            $defaultValue = $valueSample ? '1' : '0';
        } elseif (is_scalar($valueSample) && $valueSample !== null) {
            $defaultValue = (string) $valueSample;
        }

        addFieldToTable($tableName, $fieldName, $defaultValue, $datatype);
        $knownColumns[$columnKey] = true;
    } catch (PDOException $e) {
        error_log('Failed to ensure column exists: ' . $e->getMessage());
    }
}
function update($table, $field, $newValue, $whereField = null, $whereValue = null)
{
    global $pdo, $user;

    assertSqlIdentifier($table);
    assertSqlIdentifier($field, true);
    assertSqlIdentifier($whereField);

    $valueToStore = normaliseUpdateValue($newValue);

    ensureColumnExistsForUpdate($table, $field, $valueToStore);

    $executeUpdate = function ($value) use ($pdo, $table, $field, $whereField, $whereValue) {
        if ($whereField !== null) {
            $stmt = $pdo->prepare("UPDATE $table SET $field = ? WHERE $whereField = ?");
            $stmt->execute([$value, $whereValue]);
        } else {
            $stmt = $pdo->prepare("UPDATE $table SET $field = ?");
            $stmt->execute([$value]);
        }
    };

    try {
        $executeUpdate($valueToStore);
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Incorrect string value') !== false) {
            $tableConverted = ensureTableUtf8mb4($table);
            if ($tableConverted) {
                try {
                    $executeUpdate($valueToStore);
                } catch (PDOException $retryException) {
                    error_log('Retry after charset conversion failed: ' . $retryException->getMessage());
                    throw $retryException;
                }
            } else {
                $fallbackValue = is_string($valueToStore) ? @iconv('UTF-8', 'UTF-8//IGNORE', $valueToStore) : $valueToStore;
                if ($fallbackValue === false) {
                    $fallbackValue = '';
                }
                $executeUpdate($fallbackValue);
            }
        } else {
            throw $e;
        }
    }

    $date = date("Y-m-d H:i:s");
    if (!isset($user['step'])) {
        $user['step'] = '';
    }
    $sensitiveFields = ['password', 'token', 'password_panel', 'secret_code', 'datelogin'];
    $logValue = in_array(strtolower((string) $field), $sensitiveFields, true)
        ? '[redacted]'
        : (is_scalar($valueToStore) ? $valueToStore : json_encode($valueToStore, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $logss = "{$table}_{$field}_{$logValue}_{$whereField}_{$whereValue}_{$user['step']}_$date";
    if ($field != "message_count" && $field != "last_message_time") {
        $logDir = __DIR__ . '/storage';
        if (is_dir($logDir) || @mkdir($logDir, 0775, true)) {
            @file_put_contents($logDir . '/log.txt', "\n" . $logss, @filesize($logDir . '/log.txt') > 5 * 1024 * 1024 ? 0 : FILE_APPEND);
        }
    }

    clearSelectCache($table);
}
function &getSelectCacheStore()
{
    static $store = [
    'results' => [],
    'tableIndex' => [],
    ];

    return $store;
}

function clearSelectCache($table = null)
{
    $store = &getSelectCacheStore();

    if ($table === null) {
        $store['results'] = [];
        $store['tableIndex'] = [];
        return;
    }

    if (!isset($store['tableIndex'][$table])) {
        return;
    }

    foreach (array_keys($store['tableIndex'][$table]) as $cacheKey) {
        unset($store['results'][$cacheKey]);
    }

    unset($store['tableIndex'][$table]);
}

function select($table, $field, $whereField = null, $whereValue = null, $type = "select", $options = [])
{
    global $pdo;

    assertSqlIdentifier($table);
    assertSqlIdentifier($field, true);
    assertSqlIdentifier($whereField);

    $useCache = true;
    if (is_array($options) && array_key_exists('cache', $options)) {
        $useCache = (bool) $options['cache'];
    }

    $cacheKey = null;
    if ($useCache) {
        $cacheKey = hash('sha256', json_encode([
            $table,
            $field,
            $whereField,
            $whereValue,
            $type,
        ], JSON_UNESCAPED_UNICODE));

        $store = &getSelectCacheStore();
        if (isset($store['results'][$cacheKey])) {
            return $store['results'][$cacheKey];
        }
    }

    if ($type == "count") {
        $query = "SELECT COUNT(*) FROM $table";
    } else {
        $query = "SELECT $field FROM $table";
    }

    if ($whereField !== null) {
        $query .= " WHERE $whereField = :whereValue";
    }

    if (in_array($table, ['product', 'marzban_panel', 'category'], true) && ($type == "fetchAll" || $type == "FETCH_COLUMN")) {
        $query .= " ORDER BY $table.display_order, $table.id";
    }

    if ($type != "count" && $type != "fetchAll" && $type != "FETCH_COLUMN") {
        $query .= " LIMIT 1";
    }

    $result = null;
    $queryFailed = false;
    try {
        $stmt = $pdo->prepare($query);
        if ($whereField !== null) {
            $stmt->bindParam(':whereValue', $whereValue, PDO::PARAM_STR);
        }

        $stmt->execute();
        if ($type == "count") {
            $result = (int) $stmt->fetchColumn();
        } elseif ($type == "FETCH_COLUMN") {
            $results = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if ($table === 'admin' && $field === 'id_admin') {
                global $adminnumber;
                if (!is_array($results)) {
                    $results = [];
                }

                $results = array_values(array_unique(array_filter($results, function ($value) {
                    return $value !== null && $value !== '';
                })));

                if (empty($results) && isset($adminnumber) && $adminnumber !== '') {
                    $results[] = (string) $adminnumber;
                }
            }
            $result = $results;
        } elseif ($type == "fetchAll") {
            $result = $stmt->fetchAll();
        } else {
            $fetched = $stmt->fetch(PDO::FETCH_ASSOC);
            $result = $fetched === false ? null : $fetched;
        }
    } catch (PDOException $e) {
        $queryFailed = true;
        error_log("Query failed: " . $e->getMessage());
    }

    if (!$queryFailed && $useCache && $cacheKey !== null) {
        $store = &getSelectCacheStore();
        $store['results'][$cacheKey] = $result;
        if (!isset($store['tableIndex'][$table])) {
            $store['tableIndex'][$table] = [];
        }
        $store['tableIndex'][$table][$cacheKey] = true;
    }

    return $result;
}

function config_all(string $scope, bool $fresh = false): array
{
    global $pdo;
    static $cache = [];
    if ($fresh || !isset($cache[$scope])) {
        try {
            $stmt = $pdo->prepare("SELECT name, value FROM config WHERE scope = ?");
            $stmt->execute([$scope]);
            $cache[$scope] = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            error_log("Query failed: " . $e->getMessage());
            return [];
        }
    }
    return $cache[$scope];
}

function config_get(string $scope, string $name, $default = null)
{
    $all = config_all($scope);
    return array_key_exists($name, $all) ? $all[$name] : $default;
}

function sendGatewayTutorial($chat_id, $settingName)
{
    $data = json_decode((string) config_get('pay', $settingName), true);
    if (!is_array($data)) {
        return;
    }
    if ($data['type'] == "text") {
        sendmessage($chat_id, $data['text'], null, 'HTML');
    } elseif ($data['type'] == "photo") {
        sendphoto($chat_id, $data['photoid'], $data['text']);
    } elseif ($data['type'] == "video") {
        sendvideo($chat_id, $data['videoid'], $data['text']);
    }
}
function pay_user_list(string $name): array
{
    $list = config_get('pay', $name);
    $list = is_string($list) ? json_decode($list, true) : [];
    return is_array($list) ? array_values(array_map('strval', $list)) : [];
}
function pay_user_list_save(string $name, array $list): void
{
    config_set('pay', $name, json_encode(array_values(array_unique(array_map('strval', $list)))));
}
function pay_user_lists_locked(callable $fn)
{
    global $pdo;
    $got = (int) $pdo->query("SELECT GET_LOCK('paysetting_auto_lists', 5)")->fetchColumn();
    try {
        return $fn();
    } finally {
        if ($got === 1) {
            $pdo->query("SELECT RELEASE_LOCK('paysetting_auto_lists')");
        }
    }
}
function card_autoconfirm_mode(): string
{
    return config_get('pay', 'autoconfirm_mode') === 'whitelist' ? 'whitelist' : 'blacklist';
}
function card_autoconfirm_allowed($userId): bool
{
    $id = (string) $userId;
    if (in_array($id, pay_user_list('Exception_auto_cart'), true)) {
        return false;
    }
    if (card_autoconfirm_mode() === 'whitelist') {
        return in_array($id, pay_user_list('Whitelist_auto_cart'), true);
    }
    return true;
}
function config_set(string $scope, string $name, $value): void
{
    global $pdo;
    if (is_array($value)) {
        $value = json_encode($value, JSON_UNESCAPED_UNICODE);
    }
    $value = $value === null ? null : (string) $value;
    $pdo->prepare("INSERT INTO config (scope, name, value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")->execute([$scope, $name, $value]);
    config_all($scope, true);
}

function rowExists($table, $field, $value)
{
    global $pdo;

    assertSqlIdentifier($table);
    assertSqlIdentifier($field);

    try {
        $stmt = $pdo->prepare("SELECT 1 FROM $table WHERE $field = ? LIMIT 1");
        $stmt->execute([$value]);
        return $stmt->fetchColumn() !== false;
    } catch (PDOException $e) {
        error_log("Query failed: " . $e->getMessage());
        return false;
    }
}
function getPaySettingValue($name, $default = null)
{
    foreach (config_all('pay') as $payName => $payValue) {
        if (strcasecmp(trim((string) $payName), trim((string) $name)) === 0) {
            return $payValue;
        }
    }

    return $default;
}
function generateUUID()
{
    $data = openssl_random_pseudo_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

    $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));

    return $uuid;
}
function rate_arze()
{
    $ch = curl_init('https://demo.mirzabot.com/b.php');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    $response = curl_exec($ch);
    if ($response === false) {
        error_log('rate_arze failed: ' . curl_error($ch));
        return null;
    }
    $decoded = json_decode($response, true);
    if (!is_array($decoded) || !isset($decoded['result']) || !is_array($decoded['result'])) {
        error_log('rate_arze: unexpected response');
        return null;
    }
    return $decoded['result'];
}
#-----------Nano (XNO) direct-wallet gateway------------#
// Payments go straight to the admin's own Nano account; the bot only reads a Nano node and never holds a key.
// Nano transfers carry no memo, so each invoice asks for its own exact amount: the price in XNO rounded up to
// 0.001, plus a tag of 0.000001..0.000999 XNO so no other recent Nano invoice asks for the same amount. Six decimals
// can be typed by hand and sent from an exchange, not only scanned (1 XNO = 10^30 raw).
function nano_quote_raw($xno, $tag)
{
    $milli = max(1, (int) ceil(round($xno * 1000, 6)));
    return ($milli * 1000 + (int) $tag) . str_repeat('0', 24);
}
function nano_raw_to_xno($raw)
{
    $raw = str_pad(ltrim((string) $raw, '0'), 31, '0', STR_PAD_LEFT);
    $fraction = rtrim(substr($raw, -30), '0');
    return substr($raw, 0, -30) . ($fraction === '' ? '' : ".$fraction");
}
function nano_normalize_address($address)
{
    if (!preg_match('/^(?:nano|xrb)_([13][13456789abcdefghijkmnopqrstuwxyz]{59})$/', trim((string) $address), $m)) {
        return null;
    }
    return 'nano_' . $m[1];
}
function nano_rpc($action, array $params)
{
    $url = trim((string) config_get('pay', 'nanorpcurl', 'https://rainstorm.city/api'));
    if (!preg_match('~^https?://~i', $url)) {
        throw new RuntimeException('Nano node RPC URL is not set');
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['action' => $action] + $params),
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $response = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $data = $response === false ? null : json_decode($response, true);
    if ($action === 'account_history' && is_array($data) && ($data['error'] ?? null) === 'Account not found') {
        return ['history' => []]; // not opened yet: its first payments are still receivable
    }
    if ($code !== 200 || !is_array($data) || isset($data['error'])) {
        throw new RuntimeException("Nano node $action: " . ($data['error'] ?? ($response === false ? curl_error($ch) : "HTTP $code")));
    }
    return $data;
}
// Toman per XNO: the bot's own USD rate times the currency-api USD->XNO rate.
function nano_rate_toman()
{
    $rates = rate_arze();
    if ($rates === null || empty($rates['USD'])) {
        return null;
    }
    foreach (['https://latest.currency-api.pages.dev/v1/currencies/usd.min.json', 'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/usd.min.json'] as $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5]);
        $data = json_decode((string) curl_exec($ch), true);
        $xnoPerUsd = $data['usd']['xno'] ?? null;
        if (is_numeric($xnoPerUsd) && $xnoPerUsd > 0) {
            return $rates['USD'] / $xnoPerUsd;
        }
    }
    return null;
}
// $xno as an amount that no unpaid or recent Nano invoice asks for, or null when every tag for it is taken.
function nano_free_amount($xno)
{
    global $pdo;
    $used = [];
    $stmt = $pdo->prepare("SELECT dec_not_confirmed FROM payment_report WHERE Payment_Method = 'Nano' AND (payment_Status = 'Unpaid' OR time >= :since)");
    $stmt->execute([':since' => date('Y/m/d H:i:s', time() - 7 * 86400)]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $quote = json_decode((string) $row['dec_not_confirmed'], true);
        if (isset($quote['raw'])) {
            $used[(string) $quote['raw']] = true;
        }
    }
    $tags = range(1, 999);
    shuffle($tags);
    foreach ($tags as $tag) {
        $raw = nano_quote_raw($xno, $tag);
        if (!isset($used[$raw])) {
            return $raw;
        }
    }
    return null;
}
// The hash of a confirmed send of exactly $raw to $address made at or after $notBefore, or null.
function nano_find_payment($address, $raw, $notBefore, callable $rpc)
{
    $candidates = [];
    $receivable = $rpc('receivable', ['account' => $address, 'threshold' => $raw, 'source' => 'true', 'count' => '200']);
    foreach ((is_array($receivable['blocks'] ?? null) ? $receivable['blocks'] : []) as $hash => $info) {
        if (is_array($info) && ($info['amount'] ?? null) === $raw) {
            $candidates[] = (string) $hash;
        }
    }
    $history = $rpc('account_history', ['account' => $address, 'count' => '200', 'raw' => 'true']);
    foreach ((is_array($history['history'] ?? null) ? $history['history'] : []) as $entry) {
        $type = $entry['subtype'] ?? $entry['type'] ?? '';
        if (in_array($type, ['receive', 'open'], true) && ($entry['amount'] ?? null) === $raw && !empty($entry['link'])) {
            $candidates[] = (string) $entry['link']; // the send block this receive pocketed
        }
    }
    $candidates = array_values(array_unique(array_map('strtoupper', preg_grep('/^[0-9A-Fa-f]{64}$/', $candidates))));
    if (!$candidates) {
        return null;
    }
    $info = $rpc('blocks_info', ['hashes' => $candidates, 'json_block' => 'true', 'include_not_found' => 'true']);
    foreach ($candidates as $hash) {
        $block = $info['blocks'][$hash] ?? null;
        if (!is_array($block)) {
            continue;
        }
        if (($block['confirmed'] ?? null) === 'true'
            && ($block['subtype'] ?? null) === 'send'
            && ($block['amount'] ?? null) === $raw
            && nano_normalize_address($block['contents']['link_as_account'] ?? '') === $address
            && (int) ($block['local_timestamp'] ?? 0) >= $notBefore) {
            return $hash;
        }
    }
    return null;
}
function updatePaymentMessageId($response, $orderId)
{
    if (!is_array($response)) {
        error_log("Failed to send payment message for order {$orderId}: unexpected response");
        return false;
    }

    if (empty($response['ok'])) {
        error_log("Failed to send payment message for order {$orderId}: " . json_encode($response));
        return false;
    }

    if (!isset($response['result']['message_id'])) {
        error_log("Missing message_id for order {$orderId}: " . json_encode($response));
        return false;
    }

    update("payment_report", "message_id", intval($response['result']['message_id']), "id_order", $orderId);
    return true;
}
function nowPayments($payment, $price_amount, $order_id, $order_description)
{
    global $domainhosts;
    $apinowpayments = config_get('pay', "marchent_tronseller");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://api.nowpayments.io/v1/' . $payment,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS => 7000,
        CURLOPT_ENCODING => '',
        CURLOPT_SSL_VERIFYPEER => 1,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => array(
            'x-api-key:' . $apinowpayments,
            'Content-Type: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'price_amount' => $price_amount,
        'price_currency' => 'usd',
        'order_id' => $order_id,
        'order_description' => $order_description,
        'ipn_callback_url' => "https://" . $domainhosts . "/payment/nowpayment.php"
    ]));

    $response = curl_exec($curl);
    return json_decode($response, true);
}
function StatusPayment($paymentid)
{
    $apinowpayments = config_get('pay', "marchent_tronseller");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://api.nowpayments.io/v1/payment/' . $paymentid,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'GET',
        CURLOPT_HTTPHEADER => array(
            'x-api-key:' . $apinowpayments
        ),
    ));
    $response = curl_exec($curl);
    $response = json_decode($response, true);
    return $response;
}
function channel(array $id_channel)
{
    global $from_id;
    $channel_link = array();
    foreach ($id_channel as $channel) {
        if (isTelegramChatIdEmpty($channel)) {
            continue;
        }
        $response = telegram('getChatMember', [
            'chat_id' => $channel,
            'user_id' => $from_id
        ]);
        if ($response['ok']) {
            if (!in_array($response['result']['status'], ['member', 'creator', 'administrator'])) {
                $channel_link[] = $channel;
            }
        }
    }
    if (count($channel_link) == 0) {
        return [];
    } else {
        return $channel_link;
    }
}
function statsOverallText()
{
    global $pdo, $textbotlang;
    $testName = $textbotlang['common']['labels']['testServiceName'];
    $users = $pdo->query("SELECT COUNT(*) AS total, SUM(Balance) AS balance, SUM(agent != 'f') AS agents, SUM(agent = 'n') AS agents_n, SUM(agent = 'n2') AS agents_n2 FROM user")->fetch(PDO::FETCH_ASSOC);
    $sumpanel = select("marzban_panel", "*", null, null, "count");
    $stmt = $pdo->prepare("SELECT COUNT(*) AS count, SUM(price_product) AS sum FROM invoice WHERE Status != 'Unpaid' AND name_product != ?");
    $stmt->execute([$testName]);
    $sold = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT COUNT(*) AS count, SUM(price_product) AS sum, SUM(IF(time_sell BETWEEN ? AND ?, price_product, 0)) AS yesterday FROM invoice WHERE Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold') AND name_product != ?");
    $stmt->execute([strtotime('yesterday'), strtotime('today') - 1, $testName]);
    $active = $stmt->fetch(PDO::FETCH_ASSOC);
    $statisticsorder = (int) $pdo->query("SELECT COUNT(DISTINCT id_user) FROM invoice WHERE Status != 'Unpaid'")->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE name_product = ?");
    $stmt->execute([$testName]);
    $count_usertest = (int) $stmt->fetchColumn();
    $extendsum = (float) $pdo->query("SELECT SUM(price) FROM service_other WHERE type = 'extend_user' AND COALESCE(status, '') NOT IN ('unpaid', 'failed', 'reversed')")->fetchColumn();
    $invoicesum = (float) ($active['sum'] ?? 0);
    $invoicesumall = (float) ($sold['sum'] ?? 0);
    $statistics = (int) $users['total'];
    $ratecustomer = $statistics > 0 ? round(($statisticsorder / $statistics) * 100, 2) : 0;
    $avgbuy_customer = $statisticsorder > 0 ? number_format($invoicesum / $statisticsorder) : '0';
    $monthe_buy = number_format((float) ($active['yesterday'] ?? 0) * 30);
    $percent_of_extend = $invoicesum > 0 ? min(round(($extendsum / $invoicesum) * 100, 2), 100) : 0;
    $paycount = "";
    $paymentLabels = [
        'cart to cart' => $textbotlang['textbot']['cartToCart'],
        'aqayepardakht' => $textbotlang['textbot']['aqayePardakht'],
        'zarinpal' => $textbotlang['textbot']['zarinPal'],
        'dornapal' => $textbotlang['keyboard']['dornapalGateway'],
        'arze digital offline' => $textbotlang['textbot']['nowPaymentTron'],
        'Currency Rial 1' => $textbotlang['textbot']['iranPay2'],
        'Currency Rial 2' => $textbotlang['textbot']['iranPay3'],
        'Currency Rial 3' => $textbotlang['textbot']['iranPay1'],
        'paymentnotverify' => $textbotlang['textbot']['paymentNotVerify'],
        'Star Telegram' => $textbotlang['textbot']['starTelegram'],
        'AbanGateway' => $textbotlang['textbot']['iranPay4'],
        'Nano' => $textbotlang['textbot']['nanoPayment'],
    ];
    foreach ($pdo->query("SELECT SUM(price) AS sumpay, Payment_Method, COUNT(price) AS countpay FROM payment_report WHERE payment_Status = 'paid' AND Payment_Method NOT IN ('add balance by admin','low balance by admin') GROUP BY Payment_Method") as $payment) {
        $status_var = $paymentLabels[$payment['Payment_Method']] ?? $payment['Payment_Method'];
        $paycount .= sprintf($textbotlang['Admin']['report']['gatewayRow'], $status_var, $payment['countpay'], $payment['sumpay']);
    }
    return sprintf($textbotlang['Admin']['stats']['overall'], $statistics, $statisticsorder, $count_usertest, $users['balance'], $sold['count'], $active['count'], number_format($invoicesumall, 0), $invoicesum, number_format($extendsum, 0), $ratecustomer, $avgbuy_customer, $monthe_buy, $percent_of_extend, $users['agents'], $users['agents_n'], $users['agents_n2'], $sumpanel, $paycount);
}
function statsRangeText($textKey, $start_time, $end_time)
{
    global $pdo, $textbotlang;
    $testName = $textbotlang['common']['labels']['testServiceName'];
    $range = [strtotime($start_time), strtotime($end_time)];
    $stmt = $pdo->prepare("SELECT COUNT(*) AS count, SUM(price_product) AS sum FROM invoice WHERE time_sell BETWEEN ? AND ? AND Status != 'Unpaid' AND name_product != ?");
    $stmt->execute([...$range, $testName]);
    $orders = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE time_sell BETWEEN ? AND ? AND name_product = ?");
    $stmt->execute([...$range, $testName]);
    $count_test = (int) $stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT type, COUNT(*) AS count, SUM(price) AS sum FROM service_other WHERE time BETWEEN ? AND ? AND type IN ('extend_user', 'extra_user', 'extra_time_user', 'change_location') AND (type = 'change_location' OR COALESCE(status, '') NOT IN ('unpaid', 'failed', 'reversed')) GROUP BY type");
    $stmt->execute([$start_time, $end_time]);
    $services = $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM user WHERE register BETWEEN ? AND ? AND register != 'none'");
    $stmt->execute($range);
    $countuser_new = (int) $stmt->fetchColumn();
    $values = [$orders['count'], number_format((float) ($orders['sum'] ?? 0))];
    foreach (['extend_user', 'extra_user', 'extra_time_user', 'change_location'] as $type) {
        $values[] = $services[$type]['count'] ?? 0;
        $values[] = number_format((float) ($services[$type]['sum'] ?? 0));
    }
    $values[] = $count_test;
    $values[] = $countuser_new;
    if ($textKey != 'lastHour') {
        array_unshift($values, $start_time, $end_time);
    }
    return vsprintf($textbotlang['Admin']['stats'][$textKey], $values);
}
function isValidDate($date)
{
    return (strtotime($date) != false);
}
function invoiceBelongsToUser($invoice, $userId)
{
    return is_array($invoice) && isset($invoice['id_user']) && (string) $invoice['id_user'] === (string) $userId;
}
function cubepayFeeValue()
{
    $raw = config_get('pay', "feeternado") ?? '0';

    return (float) str_replace([',', '،'], '', (string) $raw);
}
function cubepayApplyFee($base, $fee)
{
    $base = intval($base);
    if ($fee <= 0) {
        return $base;
    }

    return $fee <= 100
        ? (int) ceil($base * (1 + $fee / 100))
        : $base + (int) round($fee);
}
function cubepayPayableAmount($price)
{
    $status = config_get('pay', "feestatusternado") ?? 'offfeeternado';
    if ($status !== 'onfeeternado') {
        return intval($price);
    }

    return cubepayApplyFee($price, cubepayFeeValue());
}
function abangatewayEndpoint(): ?string
{
    $endpoint = trim((string) getPaySettingValue('endpointiranpay4', ''));
    if ($endpoint === '' || $endpoint === '0') {
        return null;
    }

    $parts = parse_url($endpoint);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
        return null;
    }

    return rtrim($endpoint, '/');
}

function abangatewayCardInvoice($pay, $order_id)
{
    global $textbotlang;

    $number = preg_replace('/\D/', '', (string) ($pay['card']['number'] ?? ''));
    $rial = intval($pay['payable_rial'] ?? 0);
    $toman = intval($pay['payable_toman'] ?? 0);
    $minutes = intval($pay['minutes_left'] ?? 0);
    if (empty($pay['card_in_bot']) || $number === '' || $rial < 1 || $toman < 1 || $minutes < 1) {
        return null;
    }

    $holder = htmlspecialchars(trim((string) ($pay['card']['holder'] ?? '')), ENT_QUOTES, 'UTF-8');
    $bank = trim((string) ($pay['card']['bank'] ?? ''));
    if ($bank !== '') {
        $holder .= ' (' . htmlspecialchars($bank, ENT_QUOTES, 'UTF-8') . ')';
    }

    $lang = $textbotlang['users']['Balance'];
    return [
        'text' => sprintf($lang['abangatewayCardInvoice'], $order_id, $number, $holder, number_format($toman), $rial, $toman, $minutes),
        'keyboard' => json_encode([
            'inline_keyboard' => [
                [['text' => $textbotlang['keyboard']['copyCardNumber'], 'copy_text' => ['text' => $number]]],
                [
                    ['text' => $textbotlang['keyboard']['abangatewayCopyRial'], 'copy_text' => ['text' => (string) $rial]],
                    ['text' => $textbotlang['keyboard']['abangatewayCopyToman'], 'copy_text' => ['text' => (string) $toman]],
                ],
                [['text' => $lang['payments'], 'url' => $pay['payment_link']]],
            ],
        ]),
    ];
}

function createPayiranpay4($price, $order_id, $user_id)
{
    global $domainhosts;

    $api_key = trim((string) getPaySettingValue('apiiranpay4', ''));
    $endpoint = abangatewayEndpoint();
    if ($api_key === '' || $api_key === '0' || $endpoint === null) {
        return ['success' => false, 'message' => 'iranpay4: key or endpoint is unset'];
    }

    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => $endpoint . '/create',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $api_key,
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'amount' => intval($price),
            'order_id' => $order_id,
            'user_id' => (string) $user_id,
            'callback_url' => "https://$domainhosts/payment/iranpay4.php",
        ], JSON_UNESCAPED_UNICODE),
    ]);

    $response = curl_exec($curl);
    if ($response === false) {
        return ['success' => false, 'message' => 'iranpay4: gateway unreachable'];
    }

    return json_decode($response, true) ?: ['success' => false, 'message' => 'iranpay4: bad response'];
}

function cubepay($order_id, $price, $customer_user_id)
{
    global $domainhosts;
    $token_cubepay = config_get('pay', "apiternado");
    $amount_toman = cubepayPayableAmount($price);
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://cubevps.ir/pay/create-order.php',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token_cubepay
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'price_amount' => $amount_toman,
        'order_id' => $order_id,
        'callback_url' => "https://$domainhosts/payment/iranpay2.php",
        'redirect_after_payment' => false,
        'customer_user_id' => (string) $customer_user_id,
    ], JSON_UNESCAPED_UNICODE));

    $response = curl_exec($curl);

    $decoded = json_decode($response, true);
    if (is_array($decoded) && empty($decoded['payment_link']) && !empty($decoded['pay_page_url'])) {
        $decoded['payment_link'] = $decoded['pay_page_url'];
    }

    return $decoded;
}

function cubepayCardDetailsText($payment)
{
    global $textbotlang;

    if (empty($payment['show_card_in_bot']) || empty($payment['card']['number'])) {
        return null;
    }

    $amount  = intval($payment['pay_amount_toman'] ?? 0);
    $minutes = intval($payment['expires_in_minutes'] ?? 0);
    if ($amount < 1 || $minutes < 1) {
        return null;
    }

    $holder = trim((string) ($payment['card']['holder'] ?? ''));
    if ($holder === '') {
        $holder = '-';
    }

    $template = $textbotlang['users']['Balance']['cubepayCardDetails'] ?? '';
    if ($template === '') {
        return null;
    }

    return sprintf(
        $template,
        htmlspecialchars((string) $payment['card']['number'], ENT_QUOTES, 'UTF-8'),
        htmlspecialchars($holder, ENT_QUOTES, 'UTF-8'),
        number_format($amount),
        $minutes
    );
}
function formatBytes($bytes, $precision = 2): string
{
    global $textbotlang;
    $base = log($bytes, 1024);
    $power = $bytes > 0 ? floor($base) : 0;
    $suffixes = [
        $textbotlang['common']['units']['byte'],
        $textbotlang['common']['units']['kilobyte'],
        $textbotlang['common']['units']['megabyte'],
        $textbotlang['common']['units']['gigabyteAlt'],
        $textbotlang['common']['units']['terabyte'],
    ];
    return round(pow(1024, $base - $power), $precision) . ' ' . $suffixes[$power];
}
function generateUsername($from_id, $Metode, $username, $randomString, $text, $namecustome, $usernamecustom)
{
    $setting = config_all('setting');
    $user = select("user", "*", "id", $from_id, "select");
    if ($user == false) {
        $user = array('number_username' => '');
    }
    $randomString = trim((string) $randomString);
    if ($randomString === '')
        $randomString = bin2hex(random_bytes(4));
    $fallback = $from_id . "_" . $randomString;
    switch (usernameMethodKey($Metode)) {
        case 'usernameSequential':
            if ($username == "NOT_USERNAME" && preg_match('/^\w{3,32}$/', (string) $namecustome))
                $username = $namecustome;
            $generated = $username . "_" . $user['number_username'];
            break;
        case 'customUsername':
            $generated = $text;
            break;
        case 'customUsernameRandom':
            $generated = $text . "_" . rand(1000000, 9999999);
            break;
        case 'customTextRandom':
            $generated = $namecustome . "_" . $randomString;
            break;
        case 'customTextSequential':
            $generated = $namecustome . "_" . $setting['numbercount'];
            break;
        case 'numericIdSequential':
            $generated = $from_id . "_" . $user['number_username'];
            break;
        case 'agentCustomTextSequential':
            if ($usernamecustom == "none")
                $generated = $namecustome . "_" . $setting['numbercount'];
            else
                $generated = $usernamecustom . "_" . $user['number_username'];
            break;
        case 'numericIdRandom':
        default:
            $generated = $fallback;
    }
    $generated = trim((string) $generated, " _");
    if (strlen($generated) < 3)
        $generated = $fallback;
    return $generated;
}
function outputlink($text)
{
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $text);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, ($GLOBALS['request_exec_timeout'] ?? null) ?: 10000);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36';
    curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
    $response = curl_exec($ch);
    if ($response === false) {
        return null;
    } else {
        return $response;
    }
}

function deductBalance($user, $amount)
{
    global $pdo;
    if ($amount <= 0) {
        return true;
    }
    $minBalance = $user['agent'] == "n2" ? (intval($user['maxbuyagent']) != 0 ? -intval($user['maxbuyagent']) : null) : 0;
    $stmt = $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND (? IS NULL OR Balance - ? >= ?)");
    $stmt->execute([$amount, $user['id'], $minBalance, $amount, $minBalance]);
    clearSelectCache('user');
    return $stmt->rowCount() === 1;
}
function addBalance($userId, $amount)
{
    global $pdo;
    if ($amount <= 0) {
        return;
    }
    $stmt = $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?");
    $stmt->execute([$amount, $userId]);
    clearSelectCache('user');
}
function consumeDiscountCode($code, $userId): bool
{
    global $pdo;
    $stmt = $pdo->prepare("UPDATE discountsell SET usedDiscount = CAST(usedDiscount AS UNSIGNED) + 1 WHERE codeDiscount = ? AND CAST(usedDiscount AS UNSIGNED) < CAST(limitDiscount AS UNSIGNED)");
    $stmt->execute([$code]);
    clearSelectCache('discountsell');
    if ($stmt->rowCount() !== 1) {
        return false;
    }
    $pdo->prepare("INSERT INTO giftcodeconsumed (id_user, code) VALUES (?, ?)")->execute([$userId, $code]);
    return true;
}
function releaseDiscountCode($code, $userId): void
{
    global $pdo;
    $pdo->prepare("UPDATE discountsell SET usedDiscount = CAST(usedDiscount AS UNSIGNED) - 1 WHERE codeDiscount = ? AND CAST(usedDiscount AS UNSIGNED) > 0")->execute([$code]);
    $pdo->prepare("DELETE FROM giftcodeconsumed WHERE id_user = ? AND code = ? LIMIT 1")->execute([$userId, $code]);
    clearSelectCache('discountsell');
}
function admin_order_price(array $owner, array $product): int
{
    $price = floatval($product['price_product']);
    if (intval($owner['pricediscount'] ?? 0) != 0) {
        $price = $price - ($price * $owner['pricediscount']) / 100;
    }
    return (int) max(0, round($price));
}
function admin_extend_quote(array $owner, array $product): array
{
    $price = floatval($product['price_product']);
    if (intval($owner['pricediscount'] ?? 0) != 0) {
        $price = $price - ($price * $owner['pricediscount']) / 100;
    }
    $price = max(0, round($price));
    if ($owner['agent'] == "f") {
        $percent = config_get('shop', "chashbackextend") ?? 0;
    } else {
        $percent = (json_decode((string) config_get('shop', "chashbackextend_agent"), true) ?: [])[$owner['agent']] ?? 0;
    }
    $cashback = 0;
    if (intval($percent) != 0 && $price != 0) {
        $cashback = round(($price * $percent) / 100);
    }
    return ['price' => $price, 'cashback' => $cashback, 'charge' => max($price - $cashback, 0)];
}
function admin_extend_plans(array $invoice, array $owner): array
{
    global $pdo, $textbotlang;
    $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent AND one_buy_status = '0' ORDER BY display_order, id");
    $stmt->execute([':loc' => $invoice['Service_location'], ':agent' => $owner['agent']]);
    $rows = [];
    while ($product = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $hide = json_decode((string) $product['hide_panel'], true);
        if (is_array($hide) && in_array($invoice['Service_location'], $hide)) {
            continue;
        }
        $quote = admin_extend_quote($owner, $product);
        $rows[] = [['text' => $product['name_product'] . " - " . number_format($quote['price']) . $textbotlang['common']['labels']['tomanUnit'], 'callback_data' => "extadminplan-" . $invoice['id_invoice'] . "-" . $product['code_product']]];
    }
    return $rows;
}
function cancelPendingGatewayOrders($id_user): void
{
    global $pdo;
    $pendingInvoice = "id_user = ? AND Status = 'unpaid' AND NOT EXISTS (SELECT 1 FROM payment_report pr WHERE pr.id_order = invoice.id_payment AND pr.payment_Status IN ('Unpaid', 'waiting'))";
    $pendingService = "id_user = ? AND status = 'unpaid' AND NOT EXISTS (SELECT 1 FROM payment_report pr WHERE pr.id_order = service_other.id_payment AND pr.payment_Status IN ('Unpaid', 'waiting'))";
    $stmt = $pdo->prepare("SELECT discount_code FROM invoice WHERE $pendingInvoice AND discount_code IS NOT NULL AND discount_code != ''");
    $stmt->execute([$id_user]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $code) {
        releaseDiscountCode($code, $id_user);
    }
    $stmt = $pdo->prepare("SELECT value FROM service_other WHERE $pendingService");
    $stmt->execute([$id_user]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
        $code = json_decode((string) $value, true)['discount_code'] ?? '';
        if ($code !== '') {
            releaseDiscountCode($code, $id_user);
        }
    }
    $stmt = $pdo->prepare("DELETE FROM invoice WHERE $pendingInvoice");
    $stmt->execute([$id_user]);
    $stmt = $pdo->prepare("DELETE FROM service_other WHERE $pendingService");
    $stmt->execute([$id_user]);
    clearSelectCache('invoice');
    clearSelectCache('service_other');
}
function linkPaymentToOrder(string $order_id, $user): void
{
    if ($user['step'] == "get_step_payment_buy") {
        update("invoice", "id_payment", $order_id, "id_invoice", $user['Processing_value_one']);
        step('home', $user['id']);
    } elseif ($user['step'] == "get_step_payment_service") {
        update("service_other", "id_payment", $order_id, "id", $user['Processing_value_one']);
        step('home', $user['id']);
    }
}
function paymentOrder($order_id): array
{
    return [
        'invoice' => select("invoice", "*", "id_payment", $order_id, "select") ?: false,
        'service' => select("service_other", "*", "id_payment", $order_id, "select") ?: false,
    ];
}
function claimPaymentPaid($order_id)
{
    global $pdo;
    $stmt = $pdo->prepare("UPDATE payment_report SET payment_Status = 'paid' WHERE id_order = :id_order AND payment_Status NOT IN ('paid', 'reversed')");
    $stmt->bindValue(':id_order', $order_id);
    $stmt->execute();
    clearSelectCache('payment_report');
    return $stmt->rowCount() >= 1;
}

function payment_fix_context($order_id)
{
    global $pdo;
    $pay = select("payment_report", "*", "id_order", $order_id, "select");
    if (!$pay || $pay['payment_Status'] !== 'paid' || !empty($pay['bottype']) || ($pay['Payment_Method'] ?? null) === 'low balance by admin') {
        return null;
    }
    $linked = paymentOrder($order_id);
    $paid = intval($pay['price']);
    $ctx = ['payment' => $pay, 'type' => 'topup', 'invoice' => null, 'service_row' => null, 'order_price' => 0, 'order_failed' => false, 'service_live' => false, 'wallet_change' => $paid, 'wallet_cancel' => 0];
    $deadStates = ['removebyadmin', 'removeTime', 'removevolume', 'removebyuser', 'unpaid', 'Unpaid', 'Unsuccessful'];
    if ($linked['invoice']) {
        $ctx['type'] = 'buy';
        $ctx['invoice'] = $linked['invoice'];
        $ctx['order_price'] = intval($linked['invoice']['price_product']);
        $ctx['order_failed'] = in_array($linked['invoice']['Status'], ['unpaid', 'Unpaid', 'Unsuccessful'], true);
    } elseif ($linked['service'] && in_array($linked['service']['type'], ['extend_user', 'extra_user', 'extra_time_user'], true)) {
        $ctx['type'] = $linked['service']['type'];
        $ctx['service_row'] = $linked['service'];
        $ctx['order_price'] = intval($linked['service']['price']);
        $ctx['invoice'] = select("invoice", "*", "username", $linked['service']['username'], "select") ?: null;
        $ctx['order_failed'] = in_array($linked['service']['status'], ['unpaid', 'failed'], true);
    }
    if ($ctx['type'] !== 'topup') {
        $ctx['service_live'] = !$ctx['order_failed'] && $ctx['invoice'] && !in_array($ctx['invoice']['Status'], $deadStates, true);
        if (!$ctx['order_failed']) {
            $ctx['wallet_change'] = $paid - $ctx['order_price'];
            if ($ctx['type'] === 'buy') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM service_other WHERE username = ? AND type = 'extend_user_by_admin'");
                $stmt->execute([$ctx['invoice']['username']]);
                if ($stmt->fetchColumn() > 0) {
                    $ctx['wallet_change'] = null;
                }
            }
        }
    }
    if (($pay['wallet_change'] ?? null) !== null) {
        $ctx['wallet_change'] = intval($pay['wallet_change']);
    }
    if ($ctx['type'] === 'topup' || $ctx['order_failed'] || $ctx['service_live']) {
        $ctx['wallet_cancel'] = -intval($ctx['wallet_change']);
    }
    return $ctx;
}

function payment_fix_plan_lines($ctx)
{
    global $textbotlang;
    $t = $textbotlang['Admin']['Payment'];
    $lines = [$t['fixPlanStatus']];
    if ($ctx['type'] !== 'topup') {
        if ($ctx['order_failed']) {
            $lines[] = $t['fixPlanOrderFailed'];
        } elseif ($ctx['service_live']) {
            $lines[] = sprintf($ctx['type'] === 'buy' ? $t['fixPlanDelete'] : $t['fixPlanDisable'], $ctx['invoice']['username']);
        } else {
            $lines[] = $t['fixPlanNoService'];
        }
    }
    if ($ctx['service_live'] && $ctx['wallet_change'] === null) {
        $lines[] = $t['fixPlanWalletUnknown'];
    }
    if ($ctx['wallet_cancel'] > 0) {
        $lines[] = sprintf($t['fixPlanWalletAdd'], number_format($ctx['wallet_cancel']));
    } elseif ($ctx['wallet_cancel'] < 0) {
        $lines[] = sprintf($t['fixPlanWalletDeduct'], number_format(-$ctx['wallet_cancel']));
    }
    $lines[] = $t['fixNoteCashback'];
    return implode("\n", $lines);
}

function payment_wallet_move($userId, $delta)
{
    $delta = intval($delta);
    if ($delta === 0) {
        return 'none';
    }
    if ($delta > 0) {
        addBalance($userId, $delta);
        return 'ok';
    }
    $u = select("user", "*", "id", $userId, "select");
    return $u && deductBalance($u, -$delta) ? 'ok' : 'low';
}

function DirectPayment($order_id, $image = 'images.jpg')
{
    global $pdo, $ManagePanel, $textbotlang, $keyboardextendfnished, $keyboard, $Confirm_pay, $from_id, $message_id;
    $buyreport = config_get('topic', "buyreport");
    $admin_ids = select("admin", "id_admin", null, null, "FETCH_COLUMN");
    $otherservice = config_get('topic', "otherservice");
    $otherreport = config_get('topic', "otherreport");
    $errorreport = config_get('topic', "errorreport");
    $porsantreport = config_get('topic', "porsantreport");
    $setting = config_all('setting');
    $Payment_report = select("payment_report", "*", "id_order", $order_id, "select");
    $format_price_cart = number_format($Payment_report['price']);
    $Balance_id = select("user", "*", "id", $Payment_report['id_user'], "select");
    $linkedOrder = paymentOrder($Payment_report['id_order']);
    $get_invoice = $linkedOrder['invoice'];
    $service_order = $linkedOrder['service'];
    if (($get_invoice && $get_invoice['Status'] == "active") || (!$get_invoice && $service_order && $service_order['status'] == "paid")) {
        addBalance($Balance_id['id'], intval($Payment_report['price']));
        sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format(intval($Payment_report['price']))), $keyboard, 'HTML');
        return;
    }
    $orderType = "topup";
    $orderPrice = 0;
    if ($get_invoice) {
        $orderType = "buy";
        $orderPrice = intval($get_invoice['price_product']);
    } elseif ($service_order && in_array($service_order['type'], ['extend_user', 'extra_user', 'extra_time_user'], true)) {
        $orderType = $service_order['type'];
        $orderPrice = intval($service_order['price']);
        $serviceParams = json_decode($service_order['value'] ?? '', true) ?: [];
        $nameloc = select("invoice", "*", "username", $service_order['username'], "select");
    }
    if ($orderType != "topup") {
        $paidAmount = intval($Payment_report['price']);
        $walletPortion = max(0, $orderPrice - $paidAmount);
        addBalance($Balance_id['id'], $paidAmount - $orderPrice);
        if ($walletPortion > 0 && !deductBalance($Balance_id, $walletPortion)) {
            addBalance($Balance_id['id'], min($paidAmount, $orderPrice));
            if ($orderType != "buy") {
                update("service_other", "status", "failed", "id", $service_order['id']);
                if (!empty($serviceParams['discount_code'])) {
                    releaseDiscountCode($serviceParams['discount_code'], $Balance_id['id']);
                }
            } elseif (!empty($get_invoice['discount_code'])) {
                releaseDiscountCode($get_invoice['discount_code'], $Balance_id['id']);
                $pdo->prepare("UPDATE invoice SET discount_code = NULL WHERE id_invoice = ?")->execute([$get_invoice['id_invoice']]);
            }
            sendmessage($Balance_id['id'], $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format(min($paidAmount, $orderPrice))), $keyboard, 'HTML');
            return;
        }
    }
    $stmtReset = $pdo->prepare("UPDATE user SET Processing_value = '0', Processing_value_one = '0', Processing_value_tow = '0', Processing_value_four = '0' WHERE id = ?");
    $stmtReset->execute([$Balance_id['id']]);
    clearSelectCache('user');
    if ($orderType == "buy") {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE name_product = :name_product AND (Location = :Service_location  or Location = '/all')");
        $stmt->bindParam(':name_product', $get_invoice['name_product'], PDO::PARAM_STR);
        $stmt->bindParam(':Service_location', $get_invoice['Service_location'], PDO::PARAM_STR);
        $stmt->execute();
        $info_product = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($get_invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnVolume'] || $get_invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnService']) {
            $info_product['data_limit_reset'] = "no_reset";
            $info_product['Volume_constraint'] = $get_invoice['Volume'];
            $info_product['name_product'] = $textbotlang['users']['customSellVolume']['title'];
            $info_product['code_product'] = "customvolume";
            $info_product['Service_time'] = $get_invoice['Service_time'];
            $info_product['price_product'] = $get_invoice['price_product'];
        }
        $username_ac = $get_invoice['username'];
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $get_invoice['Service_location'], "select");
        $date = strtotime("+" . $get_invoice['Service_time'] . "days");
        if (intval($get_invoice['Service_time']) == 0) {
            $timestamp = 0;
        } else {
            $timestamp = strtotime(date("Y-m-d H:i:s", $date));
        }
        $datac = array(
            'expire' => $timestamp,
            'data_limit' => $get_invoice['Volume'] * pow(1024, 3),
            'from_id' => $Balance_id['id'],
            'username' => $Balance_id['username'],
            'type' => 'buy'
        );
        $invoiceStatusBefore = $get_invoice['Status'] ?? null;
        $claimInvoice = $pdo->prepare("UPDATE invoice SET Status = 'active' WHERE id_invoice = ? AND Status <> 'active'");
        $claimInvoice->execute([$get_invoice['id_invoice']]);
        clearSelectCache('invoice');
        if ($claimInvoice->rowCount() === 0) {
            addBalance($Balance_id['id'], $orderPrice);
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format($orderPrice)), $keyboard, 'HTML');
            return;
        }
        $dataoutput = $ManagePanel->createUser($marzban_list_get['name_panel'], $info_product['code_product'], $username_ac, $datac);
        if (!is_array($dataoutput) || empty($dataoutput['username'])) {
            update("invoice", "Status", $invoiceStatusBefore, "id_invoice", $get_invoice['id_invoice']);
            $dataoutput['msg'] = json_encode($dataoutput['msg'] ?? $dataoutput ?? 'unknown error');
            addBalance($Balance_id['id'], $orderPrice);
            if (!empty($get_invoice['discount_code'])) {
                releaseDiscountCode($get_invoice['discount_code'], $Balance_id['id']);
                $pdo->prepare("UPDATE invoice SET discount_code = NULL WHERE id_invoice = ?")->execute([$get_invoice['id_invoice']]);
            }
            sendmessage($Balance_id['id'], $textbotlang['users']['sell']['errorConfig'], $keyboard, 'HTML');
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['refundCreateFailed'], number_format($orderPrice)), $keyboard, 'HTML');
            $texterros = sprintf($textbotlang['Admin']['reportgroup']['errorConfigCreate'], $dataoutput['msg'], $Balance_id['id'], $Balance_id['username'], $marzban_list_get['name_panel']);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $texterros,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        $Shoppinginfo = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['keyboard']['viewTutorial'], 'callback_data' => "helpbtn"],
                ]
            ]
        ]);
        $output_config_link = "";
        $config = "";
        if ($marzban_list_get['config'] == "onconfig" && is_array($dataoutput['configs'])) {
            foreach ($dataoutput['configs'] as $link) {
                $config .= "\n" . $link;
            }
        }
        $output_config_link = $marzban_list_get['sublink'] == "onsublink" ? $dataoutput['subscription_url'] : "";
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "Manualsale" ? $textbotlang['textbot']['manual'] : $textbotlang['textbot']['afterPay'];
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "WGDashboard" ? $textbotlang['textbot']['wgDashboard'] : $textbotlang['textbot']['afterPay'];
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik" ? $textbotlang['textbot']['afterPayIbsng'] : $textbotlang['textbot']['afterPay'];
        if (intval($get_invoice['Service_time']) == 0)
            $get_invoice['Service_time'] = $textbotlang['users']['status']['unlimited'];
        $textcreatuser = str_replace('{username}', $dataoutput['username'], $textbotlang['textbot']['afterPay']);
        $textcreatuser = str_replace('{name_service}', $get_invoice['name_product'], $textcreatuser);
        $textcreatuser = str_replace('{location}', $marzban_list_get['name_panel'], $textcreatuser);
        $textcreatuser = str_replace('{day}', $get_invoice['Service_time'], $textcreatuser);
        $textcreatuser = str_replace('{volume}', $get_invoice['Volume'], $textcreatuser);
        $textcreatuser = str_replace('{config}', "<code>{$output_config_link}</code>", $textcreatuser);
        $textcreatuser = str_replace('{links}', $config, $textcreatuser);
        $textcreatuser = str_replace('{links2}', "{$output_config_link}", $textcreatuser);
        if ($marzban_list_get['type'] == "Manualsale" || $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik") {
            $textcreatuser = str_replace('{password}', $dataoutput['subscription_url'], $textcreatuser);
            update("invoice", "user_info", $dataoutput['subscription_url'], "id_invoice", $get_invoice['id_invoice']);
        }
        sendMessageService($marzban_list_get, $dataoutput['configs'], $output_config_link, $dataoutput['username'], $Shoppinginfo, $textcreatuser, $get_invoice['id_invoice'], $get_invoice['id_user'], $image, wireguard: $dataoutput['wireguard'] ?? []);
        if (!empty($get_invoice['discount_code'])) {
            $text_report = sprintf($textbotlang['Admin']['reportgroup']['discountCodeUsed'], $Balance_id['username'], $Balance_id['id'], $get_invoice['discount_code']);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $otherreport,
                    'text' => $text_report,
                ]);
            }
        }
        $affiliatescommission = select("affiliates", "*", null, null, "select");
        $marzbanporsant_one_buy = select("affiliates", "*", null, null, "select");
        $stmt = $pdo->prepare("SELECT * FROM invoice WHERE name_product != :name_product  AND id_user = :id_user AND Status != 'Unpaid'");
        $stmt->bindParam(':id_user', $Balance_id['id']);
        $stmt->bindParam(':name_product', $textbotlang['common']['labels']['testServiceName']);
        $stmt->execute();
        $countinvoice = $stmt->rowCount();
        if ($affiliatescommission['status_commission'] == "oncommission" && ($Balance_id['affiliates'] != null && intval($Balance_id['affiliates']) != 0)) {
            if ($marzbanporsant_one_buy['porsant_one_buy'] == "on_buy_porsant") {
                if ($countinvoice <= 1) {
                    $result = ($orderPrice * $setting['affiliatespercentage']) / 100;
                    $user_Balance = select("user", "*", "id", $Balance_id['affiliates'], "select");
                    if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['affiliates'], $admin_ids)) {
                        sendmessage($Balance_id['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
                        $scorenew = $user_Balance['score'] + 2;
                        update("user", "score", $scorenew, "id", $Balance_id['affiliates']);
                    }
                    $dateacc = date('Y/m/d H:i:s');
                    addBalance($Balance_id['affiliates'], $result);
                    $result = number_format($result);
                    $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaidFn'], $result);
                    $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaidFn'], $result, $Balance_id['affiliates'], $Balance_id['id'], $dateacc);
                    if (strlen($setting['Channel_Report']) > 0) {
                        telegram('sendmessage', [
                            'chat_id' => $setting['Channel_Report'],
                            'message_thread_id' => $porsantreport,
                            'text' => $textreportport,
                            'parse_mode' => "HTML"
                        ]);
                    }
                    sendmessage($Balance_id['affiliates'], $textadd, null, 'HTML');
                }
            } else {

                $result = ($orderPrice * $setting['affiliatespercentage']) / 100;
                $user_Balance = select("user", "*", "id", $Balance_id['affiliates'], "select");
                if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['affiliates'], $admin_ids)) {
                    sendmessage($Balance_id['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
                    $scorenew = $user_Balance['score'] + 2;
                    update("user", "score", $scorenew, "id", $Balance_id['affiliates']);
                }
                $dateacc = date('Y/m/d H:i:s');
                addBalance($Balance_id['affiliates'], $result);
                $result = number_format($result);
                $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaidFn2'], $result);
                $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaidFn2'], $result, $Balance_id['affiliates'], $Balance_id['id'], $dateacc);
                if (strlen($setting['Channel_Report']) > 0) {
                    telegram('sendmessage', [
                        'chat_id' => $setting['Channel_Report'],
                        'message_thread_id' => $porsantreport,
                        'text' => $textreportport,
                        'parse_mode' => "HTML"
                    ]);
                }
                sendmessage($Balance_id['affiliates'], $textadd, null, 'HTML');
            }
        }
        if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'usernameSequential', 'numericIdSequential', 'agentCustomTextSequential'], true)) {
            $value = intval($Balance_id['number_username']) + 1;
            update("user", "number_username", $value, "id", $Balance_id['id']);
            if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'agentCustomTextSequential'], true)) {
                $value = intval($setting['numbercount']) + 1;
                config_set('setting', "numbercount", $value);
            }
        }
        $balanceformatsell = select("user", "Balance", "id", $get_invoice['id_user'], "select")['Balance'];
        $balanceformatsell = number_format($balanceformatsell, 0);
        $balancebefore = number_format($Balance_id['Balance'], 0);
        $timejalali = jdate('Y/m/d H:i:s');
        $textonebuy = "";
        if ($countinvoice == 1) {
            $textonebuy = $textbotlang['common']['labels']['firstPurchaseAlt'];
        }
        $Response = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $Balance_id['id']],
                ],
            ]
        ]);
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['accountCreatedAfterPay'], $textonebuy, $Balance_id['id'], $Balance_id['username'], $username_ac, $get_invoice['Service_location'], $get_invoice['Service_time'], $get_invoice['name_product'], $get_invoice['Volume'], $balancebefore, $balanceformatsell, $get_invoice['id_invoice'], $Balance_id['agent'], $Balance_id['number'], $get_invoice['price_product'], $Payment_report['price'], $timejalali);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $buyreport,
                'text' => $text_report,
                'parse_mode' => "HTML",
                'reply_markup' => $Response
            ]);
        }
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {
            update("invoice", "Status", "active", "id_invoice", $get_invoice['id_invoice']);
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedService'], $username_ac, $get_invoice['Service_location'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart, $Payment_report['dec_not_confirmed']);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
    } elseif ($orderType == "extend_user") {
        $balanceformatsell = number_format(select("user", "Balance", "id", $Balance_id['id'], "select")['Balance'], 0);
        $usernamepanel = $service_order['username'];
        $codeproduct = $serviceParams['code_product'] ?? null;
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
        if ($codeproduct == "custom_volume") {
            $prodcut['code_product'] = "custom_volume";
            $prodcut['name_product'] = $nameloc['name_product'];
            $prodcut['price_product'] = $service_order['price'];
            $prodcut['Service_time'] = $serviceParams['Service_time'];
            $prodcut['Volume_constraint'] = $serviceParams['volumebuy'];
        } else {
            $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :mp2 OR Location = '/all') AND agent= :mp3 AND code_product = :mp4");
            $stmt->execute([':mp2' => $nameloc['Service_location'], ':mp3' => $Balance_id['agent'], ':mp4' => $codeproduct]);
            $prodcut = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        if ($nameloc['name_product'] == $textbotlang['common']['labels']['testServiceFn']) {
            update("invoice", "name_product", $prodcut['name_product'], "id_invoice", $nameloc['id_invoice']);
            update("invoice", "price_product", $prodcut['price_product'], "id_invoice", $nameloc['id_invoice']);
        }
        $extend = $ManagePanel->extend($marzban_list_get['Methodextend'], $prodcut['Volume_constraint'], $prodcut['Service_time'], $nameloc['username'], $prodcut['code_product'], $marzban_list_get['code_panel']);
        if ($extend['status'] == false) {
            update("service_other", "output", json_encode($extend), "id", $service_order['id']);
            update("service_other", "status", "failed", "id", $service_order['id']);
            addBalance($Balance_id['id'], $orderPrice);
            if (!empty($serviceParams['discount_code'])) {
                releaseDiscountCode($serviceParams['discount_code'], $Balance_id['id']);
            }
            sendmessage($Balance_id['id'], $textbotlang['users']['sell']['errorConfig'], $keyboard, 'HTML');
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['refundRenewFailed'], number_format($orderPrice)), $keyboard, 'HTML');
            $extend['msg'] = json_encode($extend['msg']);
            $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorRenewServiceFn'], $marzban_list_get['name_panel'], $nameloc['username'], $extend['msg']);
            sendmessage($nameloc['id_user'], $textbotlang['users']['extend']['errorSupport'], null, 'HTML');
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $textreports,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }

        update("service_other", "output", json_encode($extend), "id", $service_order['id']);
        update("service_other", "status", "paid", "id", $service_order['id']);
        if (!empty($serviceParams['discount_code'])) {
            $text_report = sprintf($textbotlang['Admin']['reportgroup']['discountCodeUsedFn'], $Balance_id['username'], $Balance_id['id'], $serviceParams['discount_code']);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $otherreport,
                    'text' => $text_report,
                ]);
            }
        }
        $keyboardextendfnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backlist'], 'callback_data' => "backorder"],
                ],
                [
                    ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        if ($Balance_id['agent'] == "f") {
            $valurcashbackextend = config_get('shop', "chashbackextend");
        } else {
            $valurcashbackextend = json_decode(config_get('shop', "chashbackextend_agent"), true)[$Balance_id['agent']];
        }
        if (intval($valurcashbackextend) != 0) {
            $result = ($orderPrice * $valurcashbackextend) / 100;
            addBalance($Balance_id['id'], $result);
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['extend']['giftChargedFn'], $result), null, 'HTML');
        }
        $priceproductformat = number_format($prodcut['price_product']);
        $textextend = sprintf($textbotlang['users']['extend']['successFn'], $usernamepanel, $prodcut['name_product'], $priceproductformat);
        sendmessage($Balance_id['id'], $textextend, $keyboardextendfnished, 'HTML');
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 2;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $timejalali = jdate('Y/m/d H:i:s');
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['renewedFn'], $Balance_id['id'], $Balance_id['username'], $usernamepanel, $nameloc['Service_location'], $prodcut['name_product'], $prodcut['Volume_constraint'], $prodcut['Service_time'], $priceproductformat, $balanceformatsell, $timejalali);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
                'parse_mode' => "HTML"
            ]);
        }
        update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {

            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedRenew'], $usernamepanel, $prodcut['name_product'], $nameloc['Service_location'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart, $Payment_report['dec_not_confirmed']);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
    } elseif ($orderType == "extra_user") {
        $usernamepanel = $service_order['username'];
        $volume = $serviceParams['volume_value'] ?? 0;
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
        $extra_volume = $ManagePanel->extra_volume($nameloc['username'], $marzban_list_get['code_panel'], $volume);
        if ($extra_volume['status'] == false) {
            update("service_other", "output", json_encode($extra_volume), "id", $service_order['id']);
            update("service_other", "status", "failed", "id", $service_order['id']);
            addBalance($Balance_id['id'], $orderPrice);
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format($orderPrice)), null, 'HTML');
            $extra_volume['msg'] = json_encode($extra_volume['msg']);
            $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorExtraVolumeFn'], $marzban_list_get['name_panel'], $nameloc['username'], $extra_volume['msg']);
            sendmessage($nameloc['id_user'], $textbotlang['users']['extraVolume']['serviceError'], null, 'HTML');
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $textreports,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        update("service_other", "output", json_encode($extra_volume), "id", $service_order['id']);
        update("service_other", "status", "paid", "id", $service_order['id']);
        $keyboardextrafnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        $volumesformat = number_format($Payment_report['price'], 0);
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $textvolume = sprintf($textbotlang['users']['extraVolume']['successFn'], $usernamepanel, $volume, $volumesformat);
        sendmessage($Balance_id['id'], $textvolume, $keyboardextrafnished, 'HTML');
        $volumes = $volume;
        if ($Payment_report['Payment_Method'] == "cart to cart") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedExtraVolume'], $volumes, $usernamepanel, $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['extraVolumeFn'], $Balance_id['id'], $volumes, $Payment_report['price'], $usernamepanel, $Balance_id['Balance']);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
                'parse_mode' => "HTML"
            ]);
        }
    } elseif ($orderType == "extra_time_user") {
        $usernamepanel = $service_order['username'];
        $tmieextra = $serviceParams['day'] ?? 0;
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
        $extra_time = $ManagePanel->extra_time($nameloc['username'], $marzban_list_get['code_panel'], $tmieextra);
        if ($extra_time['status'] == false) {
            update("service_other", "output", json_encode($extra_time), "id", $service_order['id']);
            update("service_other", "status", "failed", "id", $service_order['id']);
            addBalance($Balance_id['id'], $orderPrice);
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format($orderPrice)), null, 'HTML');
            $extra_time['msg'] = json_encode($extra_time['msg']);
            $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorExtraTimeFn'], $marzban_list_get['name_panel'], $nameloc['username'], $extra_time['msg']);
            sendmessage($Balance_id['id'], $textbotlang['users']['extraVolume']['serviceError'], null, 'HTML');
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $textreports,
                    'parse_mode' => "HTML"
                ]);
            }
            return;
        }
        update("service_other", "output", json_encode($extra_time), "id", $service_order['id']);
        update("service_other", "status", "paid", "id", $service_order['id']);
        $keyboardextrafnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        $volumesformat = number_format($Payment_report['price']);
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $textextratime = sprintf($textbotlang['users']['extraTime']['successFn'], $usernamepanel, $tmieextra, $volumesformat);
        sendmessage($Balance_id['id'], $textextratime, $keyboardextrafnished, 'HTML');
        $volumes = $tmieextra;
        if ($Payment_report['Payment_Method'] == "cart to cart") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedExtraTime'], $volumes, $usernamepanel, $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['extraTimeFn'], $Balance_id['id'], $volumes, $Payment_report['price'], $usernamepanel);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
            ]);
        }
    } else {
        addBalance($Payment_report['id_user'], intval($Payment_report['price']));
        update("payment_report", "payment_Status", "paid", "id_order", $Payment_report['id_order']);
        $Payment_report['price'] = number_format($Payment_report['price'], 0);
        $format_price_cart = $Payment_report['price'];
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['newPaymentBalanceFn'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $format_price_cart, $Balance_id['Balance'], $Payment_report['dec_not_confirmed']);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        sendmessage($Payment_report['id_user'], sprintf($textbotlang['users']['Balance']['chargedThanks'], $Payment_report['price'], $Payment_report['id_order']), null, 'HTML');
    }
}
function checkConnection($address, $port)
{
    $socket = @stream_socket_client("tcp://$address:$port", $errno, $errstr, 5);
    if ($socket) {
        fclose($socket);
        return true;
    } else {
        return false;
    }
}
function savedata($type, $namefiled, $valuefiled)
{
    global $from_id;
    if ($type == "clear") {
        $datauser = [];
        $datauser[$namefiled] = $valuefiled;
        $data = json_encode($datauser);
        update("user", "Processing_value", $data, "id", $from_id);
    } elseif ($type == "save") {
        $userdata = select("user", "*", "id", $from_id, "select");
        // Processing_value must be a JSON object string. It can also be null, "", or a
        // plain scalar left over from older flows — those decode to null/int/string.
        $dataperevieos = json_decode((string) ($userdata['Processing_value'] ?? ''), true);
        if (!is_array($dataperevieos)) {
            $dataperevieos = [];
        }
        $dataperevieos[$namefiled] = $valuefiled;
        update("user", "Processing_value", json_encode($dataperevieos), "id", $from_id);
    }
}
function finishAddPanel()
{
    global $pdo, $from_id, $textbotlang, $keyboardadmin;
    $userdata = json_decode(select("user", "Processing_value", "id", $from_id, "select")['Processing_value'], true);
    $defaultPrice = json_encode(['f' => "4000", 'n' => "4000", 'n2' => "4000"]);
    $defaultMain = json_encode(['f' => "1", 'n' => "1", 'n2' => "1"]);
    $defaultMax = json_encode(['f' => "1000", 'n' => "1000", 'n2' => "1000"]);
    $panelData = [
        'code_panel' => bin2hex(random_bytes(2)),
        'name_panel' => $userdata['namepanel'],
        'sublink' => "onsublink",
        'config' => "offconfig",
        'MethodUsername' => "numericIdRandom",
        'TestAccount' => "ONTestAccount",
        'status' => "active",
        'limit_panel' => "unlimited",
        'namecustom' => "none",
        'Methodextend' => "resetVolumeTime",
        'type' => $userdata['type'] == "pasarguard" ? "marzban" : $userdata['type'],
        'conecton' => "offconecton",
        'inboundid' => "1",
        'agent' => "all",
        'inbound_deactive' => "1",
        'inboundstatus' => "offinbounddisable",
        'url_panel' => $userdata['url_panel'],
        'linksubx' => $userdata['url_panel'],
        'username_panel' => $userdata['username'],
        'password_panel' => $userdata['password'],
        'time_usertest' => "1",
        'val_usertest' => "100",
        'priceextravolume' => $defaultPrice,
        'priceextratime' => $defaultPrice,
        'pricecustomvolume' => $defaultPrice,
        'pricecustomtime' => $defaultPrice,
        'mainvolume' => $defaultMain,
        'maxvolume' => $defaultMax,
        'maintime' => $defaultMain,
        'maxtime' => $defaultMax,
        'status_extend' => "on_extend",
        'subvip' => "offsubvip",
        'changeloc' => "offchangeloc",
        'customvolume' => json_encode(['f' => "0", 'n' => "0", 'n2' => "0"]),
        'on_hold_test' => "1",
        'version_panel' => $userdata['type'] == "pasarguard" ? "1" : "0",
    ];
    $stmt = $pdo->prepare("INSERT INTO marzban_panel (" . implode(',', array_keys($panelData)) . ") VALUES (:" . implode(', :', array_keys($panelData)) . ")");
    $stmt->execute($panelData);
    $pdo->prepare("UPDATE marzban_panel SET display_order = id WHERE id = ?")->execute([$pdo->lastInsertId()]);
    step("home", $from_id);
    sendmessage($from_id, $textbotlang['Admin']['managepanel']['addedPanel'] . " 🥳", $keyboardadmin, 'HTML');
    $panelNotes = [
        "x-ui_single" => "noteSetInboundAndDomain",
        "marzban" => "noteSetProtocolInbound",
        "WGDashboard" => "noteSetInboundId",
        "ibsng" => "noteSetGroupNameIbsng",
        "mikrotik" => "noteMikrotikAccounting",
        "hiddify" => "noteSetAdminUuid",
    ];
    if (isset($panelNotes[$panelData['type']])) {
        sendmessage($from_id, $textbotlang['Admin']['managepanel'][$panelNotes[$panelData['type']]], null, 'HTML');
    }
}
function addFieldToTable($tableName, $fieldName, $defaultValue = null, $datatype = "VARCHAR(500)")
{
    global $pdo;

    assertSqlIdentifier($tableName);
    assertSqlIdentifier($fieldName);
    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM information_schema.tables WHERE table_name = :tableName");
    $stmt->bindParam(':tableName', $tableName);
    $stmt->execute();
    $tableExists = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($tableExists['count'] == 0)
        return;
    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([$pdo->query("SELECT DATABASE()")->fetchColumn(), $tableName, $fieldName]);
    $filedExists = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($filedExists['count'] != 0)
        return;
    $query = "ALTER TABLE $tableName ADD $fieldName $datatype";
    $statement = $pdo->prepare($query);
    $statement->execute();
    if ($defaultValue != null) {
        $stmt = $pdo->prepare("UPDATE $tableName SET $fieldName= ?");
        $stmt->bindParam(1, $defaultValue);
        $stmt->execute();
    }
}
function outtypepanel($typepanel, $message)
{
    global $from_id, $panelOptions;
    if (isset($panelOptions[$typepanel])) {
        sendmessage($from_id, $message, $panelOptions[$typepanel], 'HTML');
    }
}

function addBackgroundImage($urlimage, $qrCodeResult, $backgroundPath)
{
    if (!file_exists($backgroundPath)) {
        error_log("addBackgroundImage: File not found at $backgroundPath");
        file_put_contents($urlimage, $qrCodeResult->getString());
        return;
    }

    $qrString = $qrCodeResult->getString();
    $qrCodeImage = imagecreatefromstring($qrString);
    if (!$qrCodeImage) {
        error_log("addBackgroundImage: Failed to create QR Code resource");
        return;
    }

    $backgroundImage = null;

    try {
        $backgroundImage = imagecreatefromjpeg($backgroundPath);
    } catch (Throwable $t) {
        error_log("addBackgroundImage::EXCEPTION loading image: " . $t->getMessage());
    }

    if (!$backgroundImage) {
        $lastError = error_get_last();
        error_log("addBackgroundImage::System Error: " . $lastError['message']);

        imagepng($qrCodeImage, $urlimage);
        return;
    }

    $qrCodeWidth = imagesx($qrCodeImage);
    $qrCodeHeight = imagesy($qrCodeImage);
    $backgroundWidth = imagesx($backgroundImage);
    $backgroundHeight = imagesy($backgroundImage);

    $x = ($backgroundWidth - $qrCodeWidth) / 2;
    $y = ($backgroundHeight - $qrCodeHeight) / 2;

    imagecopy($backgroundImage, $qrCodeImage, $x, $y, 0, 0, $qrCodeWidth, $qrCodeHeight);

    if (!@imagepng($backgroundImage, $urlimage)) {
        error_log("addBackgroundImage: Failed to write image to $urlimage");
        @file_put_contents($urlimage, $qrString);
    }

}

function checktelegramip()
{
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!is_string($clientIp) || $clientIp === '') {
        return false;
    }

    $clientIp = trim($clientIp);
    if (!filter_var($clientIp, FILTER_VALIDATE_IP)) {
        return false;
    }

    $telegramIpRanges = [
        ['lower' => '149.154.160.0', 'upper' => '149.154.175.255'],
        ['lower' => '91.108.4.0', 'upper' => '91.108.7.255'],
        ['lower' => '2001:67c:4e8::', 'upper' => '2001:67c:4e8:ffff:ffff:ffff:ffff:ffff']
    ];

    foreach ($telegramIpRanges as $range) {
        if (isClientIpInRange($clientIp, $range['lower'], $range['upper'])) {
            return true;
        }
    }

    return false;
}

function isClientIpInRange($clientIp, $lowerBound, $upperBound)
{
    $clientPacked = inet_pton($clientIp);
    $lowerPacked = inet_pton($lowerBound);
    $upperPacked = inet_pton($upperBound);

    if ($clientPacked === false || $lowerPacked === false || $upperPacked === false) {
        return false;
    }

    $length = strlen($clientPacked);
    if ($length !== strlen($lowerPacked) || $length !== strlen($upperPacked)) {
        return false;
    }

    return strcmp($clientPacked, $lowerPacked) >= 0 && strcmp($clientPacked, $upperPacked) <= 0;
}

function webhookSecretMatches($secret)
{
    $received = $_GET['secret'] ?? '';

    return is_string($received) && $received !== '' && hash_equals($secret, $received);
}

function ensureWebhookSecret()
{
    global $domainhosts;

    $stored = (string) (config_all('setting')['webhook_secret'] ?? '');
    if ($stored !== '') {
        return ['secret' => $stored, 'created' => false];
    }

    $secret = bin2hex(random_bytes(24));
    config_set('setting', "webhook_secret", $secret);

    $stored = (string) (config_all('setting', true)['webhook_secret'] ?? '');
    if ($stored !== '') {
        $secret = $stored;
    }

    telegram('setWebhook', [
        'url' => "https://$domainhosts/index.php?secret=$secret",
    ]);

    return ['secret' => $secret, 'created' => true];
}

function setAgentWebhook($token, $id_user, $username, $secret)
{
    global $domainhosts;

    return telegram('setWebhook', [
        'url' => "https://$domainhosts/vpnbot/{$id_user}{$username}/index.php?secret=$secret",
    ], $token);
}

function ensureAgentWebhookSecret($bot)
{
    $secret = (string) ($bot['webhook_secret'] ?? '');
    if ($secret !== '') {
        return ['secret' => $secret, 'created' => false];
    }

    if (empty($bot['bot_token'])) {
        return ['secret' => '', 'created' => false];
    }

    $secret = bin2hex(random_bytes(24));
    update("botsaz", "webhook_secret", $secret, "bot_token", $bot['bot_token']);
    setAgentWebhook($bot['bot_token'], $bot['id_user'], $bot['username'], $secret);

    return ['secret' => $secret, 'created' => true];
}

function addCronIfNotExists($cronCommand)
{
    $commands = is_array($cronCommand) ? $cronCommand : [$cronCommand];
    $commands = array_values(array_filter(array_map('trim', $commands), static function ($command) {
        return $command !== '';
    }));

    if (empty($commands)) {
        return true;
    }

    $logContext = implode('; ', $commands);

    if (!isShellExecAvailable()) {
        error_log('shell_exec is not available; unable to register cron job(s): ' . $logContext);
        return false;
    }

    $crontabBinary = getCrontabBinary();
    if ($crontabBinary === null) {
        error_log('crontab executable not found; unable to register cron job(s): ' . $logContext);
        return false;
    }

    $existingCronJobs = runShellCommand(sprintf('%s -l 2>/dev/null', escapeshellarg($crontabBinary)));
    $existingCronJobs = trim((string) $existingCronJobs);
    $cronLines = $existingCronJobs === '' ? [] : preg_split('/\r?\n/', $existingCronJobs);
    $cronLines = array_values(array_filter(array_map('trim', $cronLines), static function ($line) {
        return $line !== ''
            && stripos($line, 'no crontab for') !== 0;
    }));

    $newLineAdded = false;
    foreach ($commands as $command) {
        if (!in_array($command, $cronLines, true)) {
            $cronLines[] = $command;
            $newLineAdded = true;
        }
    }

    if (!$newLineAdded) {
        return true;
    }

    $cronLines = array_values(array_unique($cronLines));
    $cronContent = implode(PHP_EOL, $cronLines) . PHP_EOL;

    $temporaryFile = tempnam(sys_get_temp_dir(), 'cron');
    if ($temporaryFile === false) {
        error_log('Unable to create temporary file for cron job registration.');
        return false;
    }

    if (file_put_contents($temporaryFile, $cronContent) === false) {
        error_log('Unable to write cron configuration to temporary file: ' . $temporaryFile);
        unlink($temporaryFile);
        return false;
    }

    $applyMarker = 'MIRZA_CRON_OK';
    $applyOutput = runShellCommand(sprintf(
        '%s %s >/dev/null 2>&1 && echo %s',
        escapeshellarg($crontabBinary),
        escapeshellarg($temporaryFile),
        $applyMarker
    ));
    unlink($temporaryFile);

    if (strpos((string) $applyOutput, $applyMarker) === false) {
        error_log('crontab install failed; unable to register cron job(s): ' . $logContext);
        return false;
    }

    return true;
}

function removeCron($pattern)
{
    $crontabBinary = getCrontabBinary();
    if ($crontabBinary === null) {
        return false;
    }

    $crontab = escapeshellarg($crontabBinary);
    if (strpos((string) runShellCommand("$crontab -l 2>/dev/null"), $pattern) === false) {
        return true;
    }

    runShellCommand("$crontab -l 2>/dev/null | grep -vF " . escapeshellarg($pattern) . " | $crontab -");
    return true;
}

function activecron()
{
    global $domainhosts;

    if (!is_string($domainhosts) || $domainhosts === '') {
        return;
    }

    require_once __DIR__ . '/cronbot/jobs.php';

    removeCron("https://$domainhosts/cronbot/");
    removeCron(__DIR__ . '/cronbot/');

    addCronIfNotExists(mirza_cron_dispatcher_command($domainhosts));
}
function createInvoiceiranpay1($amount, $id_invoice)
{
    global $domainhosts;
    $PaySetting = config_get('pay', "marchent_floypay");
    $curl = curl_init();
    $amount = intval($amount);
    $data = [
        "ApiKey" => $PaySetting,
        "Hash_id" => $id_invoice,
        "Amount" => $amount . "0",
        "CallbackURL" => "https://$domainhosts/payment/iranpay1.php"
    ];
    curl_setopt_array($curl, array(
        CURLOPT_URL => "https://tetra98.com/api/create_order",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => json_encode($data),
        CURLOPT_HTTPHEADER => array(
            'accept: application/json',
            'Content-Type: application/json'
        ),
    ));

    $response = curl_exec($curl);
    return json_decode($response, true);
}
function sanitizeUserName($userName)
{
    $forbiddenCharacters = [
        "'",
        "\"",
        "<",
        ">",
        "--",
        "#",
        ";",
        "\\",
        "%",
        "(",
        ")"
    ];

    foreach ($forbiddenCharacters as $char) {
        $userName = str_replace($char, "", $userName);
    }

    return $userName;
}
function panelErrorText($rawError)
{
    global $textbotlang, $request_exec_timeout;
    if (is_array($rawError) || is_object($rawError)) {
        $raw = json_encode($rawError, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        $raw = trim((string) $rawError);
    }
    if ($raw === '') {
        $raw = 'unknown error';
    }
    error_log('Panel connection error: ' . $raw);
    $messages = $textbotlang['Admin']['managepanel']['panelConnection'] ?? [];
    if (empty($messages)) {
        return $raw;
    }
    $needle = strtolower($raw);
    if (str_contains($needle, 'timed out') || str_contains($needle, 'timeout') || str_contains($needle, 'operation too slow')) {
        $seconds = 0;
        if (preg_match('/after (\d+) milliseconds/', $needle, $matched)) {
            $seconds = (int) round(intval($matched[1]) / 1000);
        }
        if ($seconds < 1) {
            $seconds = (int) round(intval($request_exec_timeout ?: 10000) / 1000);
        }
        $text = sprintf($messages['timeout'], $seconds);
    } elseif (str_contains($needle, 'could not resolve') || str_contains($needle, 'name or service not known') || str_contains($needle, 'name lookup')) {
        $text = $messages['dns'];
    } elseif (str_contains($needle, 'connection refused') || str_contains($needle, 'failed to connect') || str_contains($needle, "couldn't connect") || str_contains($needle, 'connection reset')) {
        $text = $messages['refused'];
    } elseif (str_contains($needle, 'ssl') || str_contains($needle, 'certificate')) {
        $text = $messages['ssl'];
    } else {
        $text = $messages['generic'];
    }
    if (!empty($messages['detail'])) {
        $text .= sprintf($messages['detail'], htmlspecialchars($raw, ENT_NOQUOTES, 'UTF-8'));
    }
    return $text;
}
function panelProtocolsConfigured($rawProxies)
{
    $decoded = json_decode((string) $rawProxies, true);
    return is_array($decoded) && count($decoded) > 0;
}

function panelProtocolsMissingError($panelName = '')
{
    global $textbotlang;
    $panelName = (string) $panelName;
    $message = $textbotlang['Admin']['managepanel']['protocolsNotConfigured'] ?? null;
    if ($message === null) {
        $message = 'Protocols and inbounds are not configured for this location. Open panel management and run the protocol/inbound setup before selling.';
    }
    error_log('Panel protocols not configured' . ($panelName !== '' ? " [$panelName]" : ''));
    return array('error' => $message);
}
function absoluteSubscriptionUrl($subUrl, $panelUrl)
{
    $subUrl = trim((string) $subUrl);
    if ($subUrl === '') {
        return '';
    }
    if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*://#', $subUrl)) {
        return $subUrl;
    }
    if ($subUrl[0] !== '/') {
        $firstSegment = explode('/', $subUrl)[0];
        if (preg_match('/[.:]/', $firstSegment)) {
            return $subUrl;
        }
    }
    return rtrim((string) $panelUrl, '/') . '/' . ltrim($subUrl, '/');
}
function normalizePanelUrl($url)
{
    $url = trim((string) $url);
    if ($url === '') {
        return $url;
    }
    $trimmed = rtrim($url, "/");
    return $trimmed === '' ? $url : $trimmed;
}
function publickey()
{
    $privateKey = sodium_crypto_box_keypair();
    $privateKeyEncoded = base64_encode(sodium_crypto_box_secretkey($privateKey));
    $publicKey = sodium_crypto_box_publickey($privateKey);
    $publicKeyEncoded = base64_encode($publicKey);
    $presharedKey = base64_encode(random_bytes(32));
    return [
        'private_key' => $privateKeyEncoded,
        'public_key' => $publicKeyEncoded,
        'preshared_key' => $presharedKey
    ];
}
function containsHtmlMarkup($value)
{
    if (!is_string($value)) {
        return false;
    }
    return strpos($value, '<') !== false;
}
function stripCustomEmojiTags($value)
{
    if (!is_string($value) || stripos($value, '<tg-emoji') === false) {
        return $value;
    }
    $stripped = preg_replace('#<tg-emoji\b[^>]*>(.*?)</tg-emoji>#isu', '$1', $value);
    return is_string($stripped) ? $stripped : $value;
}
function splitCustomEmojiLabel($value)
{
    $text = is_string($value) ? $value : '';
    if ($text === '' || stripos($text, '<tg-emoji') === false) {
        return ['text' => $text, 'icon' => ''];
    }
    $icon = '';
    $stripped = preg_replace_callback(
        '#<tg-emoji\b[^>]*\bemoji-id\s*=\s*"(\d+)"[^>]*>(.*?)</tg-emoji>#isu',
        function ($match) use (&$icon) {
            if ($icon === '') {
                $icon = $match[1];
                return '';
            }
            return $match[2];
        },
        $text
    );
    $fallback = stripCustomEmojiTags($text);
    if (!is_string($stripped)) {
        return ['text' => $fallback, 'icon' => ''];
    }
    $stripped = trim(preg_replace('/[ \t]+/u', ' ', stripCustomEmojiTags($stripped)));
    if ($stripped === '') {
        return ['text' => $fallback, 'icon' => ''];
    }
    return ['text' => $stripped, 'icon' => $icon];
}
function customEmojiLabelText($value)
{
    $label = splitCustomEmojiLabel($value);
    return $label['text'];
}
function customEmojiLabels($labels = null)
{
    static $map = [];
    if (is_array($labels)) {
        $map = $labels;
    }
    return $map;
}
function restoreCustomEmojiLabel($value)
{
    if (!is_string($value) || $value === '' || stripos($value, '<tg-emoji') !== false) {
        return $value;
    }
    $map = customEmojiLabels();
    return $map[$value] ?? $value;
}
function applyKeyboardLabels($rows, array $labels)
{
    if (!is_array($rows)) {
        return [];
    }
    foreach ($rows as $rowKey => $row) {
        if (!is_array($row)) {
            unset($rows[$rowKey]);
            continue;
        }
        foreach ($row as $btnKey => $button) {
            if (is_array($button) && isset($button['text']) && is_string($button['text']) && isset($labels[$button['text']])) {
                $rows[$rowKey][$btnKey]['text'] = $labels[$button['text']];
            }
        }
    }
    return array_values($rows);
}
function languagechange($path_dir = null, string $lang = 'fa')
{
    global $from_id;
    $user_lang = select("user", "*", "id", $from_id);
    $lang = $user_lang ? $user_lang['lang'] : $lang;
    $allowed = ['fa', 'en', 'ar', 'ru', 'zh'];
    if (!in_array($lang, $allowed, true))
        $lang = 'fa';
    $base_dir = $path_dir ?: __DIR__;
    $texts = require $base_dir . '/lang/' . $lang . '.php';
    if (is_array($texts))
        bottext_apply_overrides($texts, $lang);
    return $texts;
}
function bottext_apply_overrides(array &$base, $lang)
{
    $overrideFile = __DIR__ . '/lang/override/' . $lang . '.php';
    if (is_file($overrideFile) && is_array($overrideTexts = include $overrideFile))
        $base = array_replace_recursive($base, $overrideTexts);
    customEmojiLabels([]);
    $row = config_all('setting');
    $raw = is_array($row) ? ($row['text_edit'] ?? null) : null;
    if (!is_string($raw) || $raw === '')
        return;
    $map = json_decode($raw, true);
    if (!is_array($map))
        return;
    $langMap = $map[$lang] ?? null;
    if (!is_array($langMap))
        return;
    $emojiLabels = [];
    foreach ($langMap as $group => $pairs) {
        if (!is_array($pairs))
            continue;
        if (!isset($base[$group]) || !is_array($base[$group]))
            $base[$group] = [];
        foreach ($pairs as $k => $v) {
            if (!is_string($v))
                continue;
            $base[$group][$k] = $v;
            foreach ([customEmojiLabelText($v), stripCustomEmojiTags($v)] as $plain) {
                if (is_string($plain) && $plain !== $v && $plain !== '')
                    $emojiLabels[$plain] = $v;
            }
        }
    }
    customEmojiLabels($emojiLabels);
}
function renewal_type_changed($currentLimitBytes, $newVolumeGb, $currentExpire = null, $newDays = null, bool $onHold = false): bool
{
    if ($currentLimitBytes !== null && (intval($currentLimitBytes) == 0) !== (intval($newVolumeGb) == 0)) {
        return true;
    }
    if ($onHold || $currentExpire === null || $newDays === null || intval($currentExpire) < 0) {
        return false;
    }
    return (intval($currentExpire) == 0) !== (intval($newDays) == 0);
}

function renewal_type_warning(array $lang, $currentLimitBytes, $newVolumeGb, $currentExpire = null, $newDays = null, bool $onHold = false): string
{
    if (!renewal_type_changed($currentLimitBytes, $newVolumeGb, $currentExpire, $newDays, $onHold)) {
        return '';
    }
    $e = $lang['users']['extend'];
    if ($currentLimitBytes !== null && (intval($currentLimitBytes) == 0) !== (intval($newVolumeGb) == 0)) {
        $from = intval($currentLimitBytes) == 0 ? $e['typeUnlimited'] : $e['typeLimited'];
        $to = intval($newVolumeGb) == 0 ? $e['typeUnlimited'] : $e['typeLimited'];
    } else {
        $from = intval($currentExpire) == 0 ? $e['typeNoExpiry'] : $e['typeTimed'];
        $to = intval($newDays) == 0 ? $e['typeNoExpiry'] : $e['typeTimed'];
    }
    return "\n\n" . sprintf($e['typeChangeWarning'], $from, $to);
}
function extendMethodKeys()
{
    return ['resetVolumeTime', 'addTimeVolumeNextMonth', 'resetTimeAddVolume', 'resetVolumeAddTime', 'addTimeConvertVolume', 'resetTimeConvertVolume', 'smartRenew'];
}
function extendMethodLabels()
{
    static $labels = null;
    if ($labels !== null)
        return $labels;
    $labels = [];
    foreach (['fa', 'en', 'ru', 'zh'] as $lang) {
        $file = __DIR__ . '/lang/' . $lang . '.php';
        if (!file_exists($file))
            continue;
        $texts = require $file;
        if (!is_array($texts))
            continue;
        bottext_apply_overrides($texts, $lang);
        foreach (extendMethodKeys() as $key) {
            $label = $texts['keyboard'][$key] ?? null;
            if (is_string($label) && trim($label) !== '')
                $labels[trim($label)] = $key;
        }
    }
    $legacyLabels = [
        'اضافه شدن زمان و تبدیل حجم کل به حجم باقی مانده' => 'addTimeConvertVolume',
        'اضافه شدن زمان و حجم به ماه بعد' => 'addTimeVolumeNextMonth',
        'ریست زمان و اضافه کردن حجم قبلی' => 'resetTimeAddVolume',
        'ریست شدن حجم و اضافه شدن زمان' => 'resetVolumeAddTime',
        'Adding time and converting total volume to remaining volume' => 'addTimeConvertVolume',
        'Adding time and volume to the next month' => 'addTimeVolumeNextMonth',
        'Reset time and add previous volume' => 'resetTimeAddVolume',
        'Reset volume and add time' => 'resetVolumeAddTime',
        'Добавление времени и преобразование общего объёма в остаточный' => 'addTimeConvertVolume',
        'Добавление времени и объёма на следующий месяц' => 'addTimeVolumeNextMonth',
        'Сброс времени и добавление предыдущего объёма' => 'resetTimeAddVolume',
        'Сброс объёма и добавление времени' => 'resetVolumeAddTime',
        '添加时间并将总流量转换为剩余流量' => 'addTimeConvertVolume',
        '将时间和流量添加到下个月' => 'addTimeVolumeNextMonth',
        '重置时间并添加之前的流量' => 'resetTimeAddVolume',
        '重置流量并添加时间' => 'resetVolumeAddTime',
    ];
    $labels += $legacyLabels;
    return $labels;
}
function extendMethodKey($value, $default = 'resetVolumeTime')
{
    $value = is_string($value) ? trim($value) : '';
    if ($value === '')
        return $default;
    if (in_array($value, extendMethodKeys(), true))
        return $value;
    $labels = extendMethodLabels();
    return $labels[$value] ?? $default;
}
function usernameMethodKeys()
{
    return ['usernameSequential', 'numericIdRandom', 'customUsername', 'customUsernameRandom', 'customTextRandom', 'customTextSequential', 'numericIdSequential', 'agentCustomTextSequential'];
}
function usernameMethodLabels()
{
    static $labels = null;
    if ($labels !== null)
        return $labels;
    $labels = [];
    $aliases = [
        'customUsername' => ['users.customusername'],
        'agentCustomTextSequential' => ['keyboard.usernameMethodAgentCustom'],
    ];
    foreach (['fa', 'en', 'ru', 'zh'] as $lang) {
        $file = __DIR__ . '/lang/' . $lang . '.php';
        if (!file_exists($file))
            continue;
        $texts = require $file;
        if (!is_array($texts))
            continue;
        bottext_apply_overrides($texts, $lang);
        foreach (usernameMethodKeys() as $key) {
            $candidates = [
                $texts['keyboard'][$key] ?? null,
                $texts['common']['labels'][$key] ?? null,
            ];
            foreach ($aliases[$key] ?? [] as $alias) {
                [$group, $name] = explode('.', $alias, 2);
                $candidates[] = $texts[$group][$name] ?? null;
            }
            foreach ($candidates as $label) {
                if (is_string($label) && trim($label) !== '')
                    $labels[trim($label)] = $key;
            }
        }
    }
    return $labels;
}
function usernameMethodKey($value, $default = 'numericIdRandom')
{
    $value = is_string($value) ? trim($value) : '';
    if ($value === '')
        return $default;
    if (in_array($value, usernameMethodKeys(), true))
        return $value;
    $labels = usernameMethodLabels();
    return $labels[$value] ?? $default;
}
function createqrcode($contents)
{
    $contents = (string) $contents;
    if ($contents === '') {
        return null;
    }
    if (!mb_check_encoding($contents, 'UTF-8')) {
        $contents = mb_convert_encoding($contents, 'UTF-8', 'UTF-8');
        if ($contents === false || $contents === '') {
            return null;
        }
    }
    $builder = new Builder(
        writer: new PngWriter(),
        writerOptions: [],
        data: $contents,
        encoding: new Encoding('UTF-8'),
        errorCorrectionLevel: ErrorCorrectionLevel::High,
        size: 500,
        margin: 10,
    );

    try {
        return $builder->build();
    } catch (\Throwable $e) {
        error_log('createqrcode failed: ' . $e->getMessage());
        return null;
    }
}
function qrTempPath($filename)
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mirzabot_qr';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        $dir = sys_get_temp_dir();
    }
    return rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($filename, DIRECTORY_SEPARATOR);
}
function sanitize_recursive(array $data): array
{
    $sanitized_data = [];
    foreach ($data as $key => $value) {
        $sanitized_key = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');
        if (is_array($value)) {
            $sanitized_data[$sanitized_key] = sanitize_recursive($value);
        } elseif (is_string($value)) {
            $sanitized_data[$sanitized_key] = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        } elseif (is_int($value)) {
            $sanitized_data[$sanitized_key] = filter_var($value, FILTER_SANITIZE_NUMBER_INT);
        } elseif (is_float($value)) {
            $sanitized_data[$sanitized_key] = filter_var($value, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        } elseif (is_bool($value) || is_null($value)) {
            $sanitized_data[$sanitized_key] = $value;
        } else {
            $sanitized_data[$sanitized_key] = $value;
        }
    }
    return $sanitized_data;
}

function check_active_btn($keyboard, $text_var)
{
    $trace_keyboard = json_decode($keyboard, true)['keyboard'];
    $status = false;
    foreach ($trace_keyboard as $callback_set) {
        foreach ($callback_set as $keyboard) {
            if ($keyboard['text'] == $text_var) {
                $status = true;
                break;
            }
        }
    }
    return $status;
}
function deleteFolder($folderPath)
{
    if (!is_dir($folderPath))
        return false;

    $files = array_diff(scandir($folderPath), ['.', '..']);

    foreach ($files as $file) {
        $filePath = $folderPath . DIRECTORY_SEPARATOR . $file;
        if (is_dir($filePath)) {
            deleteFolder($filePath);
        } else {
            unlink($filePath);
        }
    }

    return rmdir($folderPath);
}
function isBase64($string)
{
    if (base64_encode(base64_decode($string, true)) === $string) {
        return true;
    }
    return false;
}
function sendMessageService($panel_info, $config, $sub_link, $username_service, $reply_markup, $caption, $invoice_id, $user_id = null, $image = 'images.jpg', $wireguard = [])
{
    global $setting, $from_id, $textbotlang;
    if (!check_active_btn($setting['keyboardmain'], "text_help"))
        $reply_markup = null;
    $user_id = $user_id == null ? $from_id : $user_id;
    if (isTelegramChatIdEmpty($user_id)) {
        return;
    }
    $STATUS_SEND_MESSAGE_PHOTO = $panel_info['config'] == "onconfig" && (is_array($config) ? count($config) : 0) != 1 ? false : true;
    $out_put_qrcode = "";
    if ($panel_info['sublink'] == "onsublink" && $panel_info['config']) {
        $out_put_qrcode = $sub_link;
    } elseif ($panel_info['sublink'] == "onsublink") {
        $out_put_qrcode = $sub_link;
    } elseif ($panel_info['config'] == "onconfig") {
        $out_put_qrcode = $config[0];
    }
    if ($STATUS_SEND_MESSAGE_PHOTO) {
        if ($panel_info['type'] == "WGDashboard") {
            $urlimage = qrTempPath("{$panel_info['inboundid']}_{$invoice_id}.conf");
            if (@file_put_contents($urlimage, $sub_link) === false) {
                sendmessage($user_id, $caption, $reply_markup, 'HTML');
            } else {
                telegram('senddocument', [
                    'chat_id' => $user_id,
                    'document' => new CURLFile($urlimage),
                    'reply_markup' => $reply_markup,
                    'caption' => $caption,
                    'parse_mode' => "HTML",
                ]);
                @unlink($urlimage);
            }
        } else {
            $urlimage = qrTempPath("$user_id$invoice_id.png");
            $qrCode = createqrcode($out_put_qrcode);
            $photoSent = false;
            if ($qrCode !== null && @file_put_contents($urlimage, $qrCode->getString()) !== false) {
                addBackgroundImage($urlimage, $qrCode, $image);
                $response = telegram('sendphoto', [
                    'chat_id' => $user_id,
                    'photo' => new CURLFile($urlimage),
                    'reply_markup' => $reply_markup,
                    'caption' => $caption,
                    'parse_mode' => "HTML",
                ]);
                $photoSent = is_array($response) && !empty($response['ok']);
                @unlink($urlimage);
            }
            if (!$photoSent) {
                sendmessage($user_id, $caption, $reply_markup, 'HTML');
            }
        }
    } else {
        sendmessage($user_id, $caption, $reply_markup, 'HTML');
    }
    if ($panel_info['config'] == "onconfig" && $setting['status_keyboard_config'] == "1") {
        if (is_array($config)) {
            sendmessage($user_id, $textbotlang['users']['status']['getConfigHint'], keyboard_config($config, $invoice_id, false), 'HTML');
        }
    }
    sendWireguardFiles($user_id, $wireguard, $username_service);
}
function sendWireguardFiles($user_id, $links, $username)
{
    global $textbotlang;
    if (!is_array($links)) {
        return;
    }
    $wireguardLinks = array_values(array_filter($links, fn($link) => is_string($link) && stripos(trim($link), 'wireguard://') === 0));
    foreach ($wireguardLinks as $index => $link) {
        [$main] = explode('#', substr(trim($link), strlen('wireguard://')), 2);
        [$auth, $queryString] = array_pad(explode('?', $main, 2), 2, '');
        $at = strrpos($auth, '@');
        $endpoint = rtrim(substr($auth, $at === false ? 0 : $at + 1), '/');
        parse_str(str_replace('+', '%2B', $queryString), $rawQuery);
        $query = [];
        foreach ($rawQuery as $key => $value) {
            $query[strtolower(str_replace(['_', '-'], '', $key))] = is_array($value) ? reset($value) : $value;
        }
        $privateKey = $at === false ? ($query['privatekey'] ?? '') : rawurldecode(substr($auth, 0, $at));
        $publicKey = $query['publickey'] ?? ($query['peerpublickey'] ?? '');
        if ($endpoint === '' || $privateKey === '' || $publicKey === '') {
            continue;
        }
        $conf = "[Interface]\nPrivateKey = $privateKey\n";
        $conf .= !empty($query['address']) ? "Address = {$query['address']}\n" : "";
        $conf .= !empty($query['dns']) ? "DNS = {$query['dns']}\n" : "";
        $conf .= !empty($query['mtu']) ? "MTU = {$query['mtu']}\n" : "";
        $conf .= "\n[Peer]\nPublicKey = $publicKey\n";
        $conf .= !empty($query['presharedkey']) ? "PresharedKey = {$query['presharedkey']}\n" : "";
        $conf .= "AllowedIPs = " . ($query['allowedips'] ?? '0.0.0.0/0, ::/0') . "\n";
        $conf .= "Endpoint = $endpoint\n";
        $conf .= "PersistentKeepalive = " . ($query['keepalive'] ?? ($query['persistentkeepalive'] ?? '25')) . "\n";
        $fileName = (substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $username), 0, 12) ?: 'wireguard') . (count($wireguardLinks) > 1 ? "_" . ($index + 1) : "") . ".conf";
        $filePath = qrTempPath(bin2hex(random_bytes(6)) . ".conf");
        if (@file_put_contents($filePath, $conf) === false) {
            continue;
        }
        telegram('sendDocument', [
            'chat_id' => $user_id,
            'document' => new CURLFile($filePath, 'text/plain', $fileName),
            'caption' => $textbotlang['users']['status']['wireguardFile'],
        ]);
        @unlink($filePath);
    }
}
function isValidInvitationCode($setting, $fromId, $verfy_status)
{
    global $textbotlang;

    if ($setting['verifybucodeuser'] == "onverify" && $verfy_status != 1) {
        sendmessage($fromId, $textbotlang['users']['account']['verified'], null, 'html');
        update("user", "verify", "1", "id", $fromId);
        update("user", "cardpayment", "1", "id", $fromId);
    }
}
function createPayZarinpal($price, $order_id)
{
    global $domainhosts;
    $marchent_zarinpal = config_get('pay', "merchant_zarinpal");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://payment.zarinpal.com/pg/v4/payment/request.json',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Accept: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        "merchant_id" => $marchent_zarinpal,
        "currency" => "IRT",
        "amount" => $price,
        "callback_url" => "https://$domainhosts/payment/zarinpal.php",
        "description" => $order_id,
        "metadata" => array(
            "order_id" => $order_id
        )
    ]));
    $response = curl_exec($curl);
    return json_decode($response, true);
}
function createPayVariza($price, $order_id)
{
    global $domainhosts;
    $api_token = trim((string) getPaySettingValue('variza_api_token', ''));
    if ($api_token === '' || $api_token === '0') {
        return ['error' => 'variza_api_token not set'];
    }
    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => 'https://variza.ir/api/v1/pay',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $api_token,
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'amount' => (int) $price,
            'return_url' => 'https://' . $domainhosts . '/payment/variza.php?order=' . $order_id,
            'title' => 'Mirza order ' . $order_id,
            'expires_in' => '1h',
        ], JSON_UNESCAPED_UNICODE),
    ]);
    $response = curl_exec($curl);
    if ($response === false) {
        $err = curl_error($curl);
        return ['error' => 'curl: ' . $err];
    }
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        return ['error' => 'invalid json', 'raw' => $response, 'http_code' => $httpCode];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        return ['error' => 'http ' . $httpCode, 'raw' => $response, 'decoded' => $decoded, 'http_code' => $httpCode];
    }
    return $decoded;
}
function dornapalEnabled(): bool
{
    return config_get('pay', 'dornapal_status') === 'ondornapal'
        && !in_array(trim((string) config_get('pay', 'dornapal_merchant_key')), ['', '0'], true)
        && !in_array(trim((string) config_get('pay', 'dornapal_webhook_secret')), ['', '0'], true);
}

function dornapalRequest(string $operation, array $data, ?string $idempotencyKey = null): array
{
    $merchantKey = trim((string) config_get('pay', 'dornapal_merchant_key'));

    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($idempotencyKey !== null) {
        $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
    }

    $payload = json_encode(['merchant_key' => $merchantKey] + $data, JSON_THROW_ON_ERROR);
    $request = new CurlRequest('https://api.dornapal.ir/api/v1/payments/' . $operation);
    $request->setHeaders($headers);
    $request->verifySsl();
    $response = $request->post($payload);
    if ($idempotencyKey !== null && in_array($response['status'], [null, 429, 500, 503], true)) {
        $response = $request->post($payload);
    }

    $decoded = json_decode((string) $response['body'], true);
    $status = (int) $response['status'];
    if ($status !== 200 || !is_array($decoded['data'] ?? null)) {
        error_log("Dornapal {$operation} failed (HTTP {$status})");
        return ['error' => (string) ($decoded['code'] ?? "HTTP {$status}")];
    }

    return $decoded['data'];
}

function createPayDornapal(int $amount, string $orderId, string $idempotencyKey): ?array
{
    global $usernamebot;

    $botUsername = ltrim(trim((string) $usernamebot), '@');
    if (!preg_match('/\A[A-Za-z0-9_]{5,32}\z/', $botUsername)) {
        error_log("Dornapal return link requires a valid bot username for order {$orderId}");
        return null;
    }

    $data = dornapalRequest('request', [
        'amount' => $amount,
        'currency' => 'IRT',
        'order_id' => $orderId,
        'callback_url' => 'https://t.me/' . $botUsername . '?start=' . rawurlencode('dp_' . $orderId),
    ], $idempotencyKey);
    if (isset($data['error'])) {
        throw new RuntimeException("Dornapal error {$data['error']}");
    }

    $url = $data['paymentUrl'] ?? null;
    if (($data['code'] ?? null) !== 100
        || !dornapalIdentifier($data['authority'] ?? null)
        || !is_string($url)
        || !filter_var($url, FILTER_VALIDATE_URL)
        || parse_url($url, PHP_URL_SCHEME) !== 'https') {
        error_log("Dornapal could not create order {$orderId}");
        return null;
    }

    return $data;
}

function dornapalIdentifier($value): bool
{
    return is_string($value) && preg_match('/\A[\x21-\x7e]{1,255}\z/', $value) === 1;
}

function dornapalCardInvoice(string $authority, int $requestedToman): ?array
{
    global $textbotlang;

    $request = new CurlRequest('https://api.dornapal.ir/api/v1/public/payments/' . rawurlencode($authority));
    $request->setHeaders(['Accept: application/json']);
    $request->verifySsl();
    $details = json_decode((string) $request->get()['body'], true);
    $payment = $details['payment'] ?? [];
    $method = $details['paymentMethod'] ?? [];
    $payable = (int) ($method['payableAmount']['amount'] ?? 0);
    $deadline = strtotime((string) ($payment['deadlineAt'] ?? ''));
    if (($payment['authority'] ?? null) !== $authority
        || ($payment['status'] ?? null) !== 'PENDING'
        || (int) ($payment['requestedAmount']['amount'] ?? 0) !== $requestedToman * 10
        || ($method['type'] ?? null) !== 'CARD_TO_CARD'
        || ($method['payableAmount']['currency'] ?? null) !== 'IRR'
        || $payable < 1
        || count($method['transfers'] ?? []) !== 1
        || $deadline <= time()) {
        return null;
    }

    $lang = $textbotlang['users']['Balance'];
    $cardLines = [];
    $rows = [];
    foreach ($method['destinations'] ?? [] as $card) {
        $number = (string) ($card['cardNumber'] ?? '');
        if (!preg_match('/\A[0-9]{16}\z/', $number)) {
            continue;
        }
        $cardText = sprintf($lang['dornapalCardDetails'], $number);
        if (!empty($card['bank']['name'])) {
            $cardText .= "\n" . sprintf($lang['dornapalCardBank'], htmlspecialchars((string) $card['bank']['name'], ENT_QUOTES, 'UTF-8'));
        }
        if (!empty($card['holderName'])) {
            $cardText .= "\n" . sprintf($lang['dornapalCardHolder'], htmlspecialchars((string) $card['holderName'], ENT_QUOTES, 'UTF-8'));
        }
        $cardLines[] = $cardText;
        $rows[] = [[
            'text' => $textbotlang['keyboard']['copyCardNumber'] . ' ' . $number,
            'copy_text' => ['text' => $number],
        ]];
    }
    if ($rows === []) {
        return null;
    }
    $deadlineTime = (new DateTimeImmutable('@' . $deadline))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('H:i:s');
    $rows[] = [[
        'text' => $textbotlang['keyboard']['dornapalCopyRial'],
        'copy_text' => ['text' => (string) $payable],
    ]];

    return [
        'text' => sprintf($lang['dornapalCardInvoice'], number_format($payable), $deadlineTime, implode("\n\n", $cardLines)),
        'keyboard' => json_encode(['inline_keyboard' => $rows]),
    ];
}

function dornapalWebhookEvent(string $raw, string $timestamp, string $signature, string $eventId, string $secret, int $now): ?array
{
    if ($secret === '' || $secret === '0'
        || !preg_match('/\A[0-9]{1,12}\z/', $timestamp)
        || abs($now - (int) $timestamp) > 900
        || !preg_match('/\A[0-9a-f]{64}\z/', $signature)
        || !hash_equals(hash_hmac('sha256', $timestamp . '.' . $raw, $secret), $signature)) {
        return null;
    }

    $event = json_decode($raw, true);
    if (!preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $eventId)
        || ($event['eventId'] ?? null) !== $eventId
        || ($event['type'] ?? null) !== 'PAYMENT_CONFIRMED'
        || !dornapalIdentifier($event['payment']['authority'] ?? null)) {
        return null;
    }

    return $event;
}

function dornapalVerificationMatches(array $verification, array $payment): bool
{
    $confirmed = $verification['payment'] ?? [];
    $requested = $confirmed['amounts']['requested'] ?? [];

    return in_array($verification['code'] ?? null, [100, 201], true)
        && ($confirmed['status'] ?? null) === 'CONFIRMED'
        && ($confirmed['authority'] ?? null) === $payment['dec_not_confirmed']
        && ($confirmed['orderId'] ?? null) === $payment['id_order']
        && ($requested['currency'] ?? null) === 'IRR'
        && ($requested['amount'] ?? null) === (string) ((int) $payment['price'] * 10);
}

function dornapalReportError(string $message): void
{
    $channel = config_get('setting', 'Channel_Report');
    if (!empty($channel)) {
        telegram('sendmessage', [
            'chat_id' => $channel,
            'message_thread_id' => config_get('topic', 'errorreport'),
            'text' => $message,
            'parse_mode' => 'HTML',
        ]);
    }
}

function dornapalSettle(string $authority, bool $fromCron = false): string
{
    global $pdo, $textbotlang;

    $stmt = $pdo->prepare("SELECT * FROM payment_report
        WHERE Payment_Method = 'dornapal' AND BINARY dec_not_confirmed = ? LIMIT 1");
    $stmt->execute([$authority]);
    $payment = $stmt->fetch();
    if (!$payment) {
        return 'unknown';
    }
    if ($payment['payment_Status'] === 'paid') {
        return 'done';
    }

    $verified = dornapalRequest('verify', ['authority' => $authority]);
    $orderId = $payment['id_order'];
    $trackingCode = $verified['payment']['trackingCode'] ?? null;
    $report = sprintf($textbotlang['paymentGateway']['reportDornapal'], $payment['id_user'],
        number_format((int) $payment['price']), $orderId,
        dornapalIdentifier($trackingCode) ? htmlspecialchars($trackingCode, ENT_QUOTES, 'UTF-8') : '-');
    if (isset($verified['error'])) {
        if (!in_array($verified['error'], ['-200', '-206'], true)) {
            return 'unavailable';
        }
        if (!$fromCron) {
            dornapalReportError($textbotlang['paymentGateway']['dornapalInvalidKey'] . "\n" . $report);
        }
        return 'rejected';
    }
    if (($verified['payment']['status'] ?? null) !== 'CONFIRMED') {
        return 'pending';
    }
    if (!dornapalVerificationMatches($verified, $payment)) {
        error_log("Dornapal verification mismatch for order {$orderId}");
        $pdo->prepare("UPDATE payment_report SET payment_Status = 'expire' WHERE id = ? AND payment_Status = 'Unpaid'")
            ->execute([$payment['id']]);
        dornapalReportError($textbotlang['paymentGateway']['dornapalMismatch'] . "\n" . $report);
        return 'mismatch';
    }
    if (!claimPaymentPaid($orderId)) {
        return 'done';
    }

    try {
        dornapalDeliver($payment);
    } catch (Throwable $error) {
        error_log("Dornapal delivery needs review for order {$orderId}: " . $error->getMessage());
        dornapalReportError($textbotlang['paymentGateway']['dornapalDeliveryError'] . "\n" . $report);
        return 'review';
    }

    $channel = config_get('setting', 'Channel_Report');
    if (!empty($channel)) {
        telegram('sendmessage', [
            'chat_id' => $channel,
            'message_thread_id' => config_get('topic', 'paymentreport'),
            'text' => $report,
            'parse_mode' => 'HTML',
        ]);
    }
    return 'done';
}

function dornapalDeliver(array $payment): void
{
    global $ManagePanel, $from_id, $textbotlang, $keyboard, $keyboardextendfnished, $Confirm_pay;

    $oldFromId = $from_id;
    $oldLanguage = $textbotlang;
    $from_id = $payment['id_user'];
    try {
        $textbotlang = languagechange();
        $ManagePanel ??= new ManagePanel();
        DirectPayment($payment['id_order'], __DIR__ . '/images.jpg');

        $cashback = (int) config_get('pay', 'chashbackdornapal', '0');
        $reward = intdiv((int) $payment['price'] * $cashback, 100);
        if ($reward > 0) {
            addBalance($from_id, $reward);
            sendmessage($from_id, sprintf($textbotlang['paymentGateway']['giftReport'], $reward), null, 'HTML');
        }
    } finally {
        $from_id = $oldFromId;
        $textbotlang = $oldLanguage;
    }
}

function createPayaqayepardakht($price, $order_id)
{
    global $domainhosts;
    $merchant_aqayepardakht = config_get('pay', "merchant_id_aqayepardakht");
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://panel.aqayepardakht.ir/api/v2/create',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Accept: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'pin' => $merchant_aqayepardakht,
        'amount' => $price,
        'callback' => $domainhosts . "/payment/aqayepardakht.php",
        'invoice_id' => $order_id,
    ]));
    $response = curl_exec($curl);
    return json_decode($response, true);
}
function parseConfigs($input)
{
    $lines = explode("\n", $input);
    $configs = [];

    $currentName = null;
    $currentData = [];

    foreach ($lines as $line) {
        $line = trim($line);

        if (strpos($line, '#') === 0) {
            if ($currentName && $currentData) {
                $configs[] = [
                    'name' => $currentName,
                    'config' => implode("\n", $currentData)
                ];
            }
            $currentName = trim(substr($line, 1));
            $currentData = [];
        } else {
            if ($line !== '') {
                $currentData[] = $line;
            }
        }
    }
    if ($currentName && $currentData) {
        $configs[] = [
            'name' => $currentName,
            'config' => implode("\n", $currentData)
        ];
    }

    return $configs;
}

function mirzaRemoveInstallerPath($path)
{
    if (is_link($path) || is_file($path)) {
        return @unlink($path);
    }
    if (!is_dir($path)) {
        return true;
    }

    $entries = @scandir($path);
    if ($entries === false) {
        return false;
    }

    $removed = true;
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $removed = mirzaRemoveInstallerPath($path . '/' . $entry) && $removed;
    }

    return @rmdir($path) && $removed;
}

function mirzaInstallerNoticeTexts()
{
    global $textbotlang;
    $lang = is_array($textbotlang) && !empty($textbotlang) ? $textbotlang : null;
    if ($lang === null) {
        $lang = @include __DIR__ . '/lang/fa.php';
    }
    $notice = is_array($lang) ? ($lang['Admin']['installerNotice'] ?? null) : null;
    return [
        'user' => $notice['user'] ?? 'The bot is temporarily unavailable. Please try again later.',
        'admin' => $notice['admin'] ?? 'The install folder still exists on the server and the bot could not remove it. Delete it manually to bring the bot back.',
    ];
}

function mirzaShouldAlertInstallerAdmin($cooldown = 3600)
{
    $cacheDir = __DIR__ . '/storage/cache';
    if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
        return true;
    }
    $marker = $cacheDir . '/installer_notice';
    $last = @file_get_contents($marker);
    if ($last !== false && (time() - intval($last)) < $cooldown) {
        return false;
    }
    @file_put_contents($marker, (string) time());
    return true;
}

function mirzaNotifyInstallerBlocked()
{
    global $from_id, $adminnumber;
    if (!function_exists('sendmessage')) {
        return;
    }
    $texts = mirzaInstallerNoticeTexts();
    $adminId = isset($adminnumber) ? trim((string) $adminnumber) : '';
    $userId = isset($from_id) ? trim((string) $from_id) : '';
    $userIsAdmin = $adminId !== '' && $userId === $adminId;
    if ($userId !== '' && !isTelegramChatIdEmpty($userId)) {
        sendmessage($userId, $userIsAdmin ? $texts['admin'] : $texts['user'], null, 'HTML');
    }
    if (!$userIsAdmin && $adminId !== '' && mirzaShouldAlertInstallerAdmin()) {
        sendmessage($adminId, $texts['admin'], null, 'HTML');
    }
}

function mirzaStopForInstaller($message)
{
    error_log($message);
    mirzaNotifyInstallerBlocked();
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo $message;
    exit;
}

function mirzaEnsureInstallerRemoved()
{
    $installerDirectory = __DIR__ . '/install';
    if (!is_dir($installerDirectory)) {
        return;
    }

    if (!mirzaRemoveInstallerPath($installerDirectory)) {
        mirzaStopForInstaller('Mirza install folder still exists and could not be removed automatically; delete it manually to enable the bot.');
    }
}

function extend_product_keyboard(array $invoice, array $user, ?string $category, ?string $month, string $backCallback): string
{
    global $pdo, $textbotlang;
    $sql = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent AND one_buy_status = '0'";
    $params = [':loc' => $invoice['Service_location'], ':agent' => $user['agent']];
    if ($category !== null) {
        $sql .= " AND category = :category";
        $params[':category'] = $category;
    }
    if ($month !== null && $month !== '') {
        $sql .= " AND Service_time = :monthe";
        $params[':monthe'] = $month;
    }
    $sql .= " ORDER BY display_order, id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $showPrice = config_get('shop', "statusshowprice");
    $kb = ['inline_keyboard' => []];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $hidden = json_decode((string) $row['hide_panel'], true);
        if (is_array($hidden) && in_array($invoice['Service_location'], $hidden))
            continue;
        $price = $row['price_product'];
        if (intval($user['pricediscount']) != 0)
            $price = $price - ($price * $user['pricediscount']) / 100;
        $label = $row['name_product'];
        if ($showPrice != "offshowprice")
            $label .= " - " . number_format($price) . $textbotlang['common']['labels']['tomanUnit'];
        $kb['inline_keyboard'][] = [['text' => $label, 'callback_data' => "serviceextendselect_" . $row['code_product']]];
    }
    if ($invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnVolume'] || $invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnService']) {
        $kb['inline_keyboard'][] = [['text' => $textbotlang['keyboard']['selectCurrentService'], 'callback_data' => "serviceextendselect_pre"]];
    }
    $kb['inline_keyboard'][] = [['text' => $textbotlang['keyboard']['backToPreviousMenu'], 'callback_data' => $backCallback]];
    return json_encode($kb);
}
function &idle_notice_cache(): array
{
    static $cache = [];
    return $cache;
}
function idle_notice_preload(array $keys): void
{
    global $pdo;
    $cache = &idle_notice_cache();
    foreach (array_chunk(array_values(array_unique($keys)), 500) as $chunk) {
        $stmt = $pdo->prepare("SELECT * FROM idle_notice_state WHERE item_key IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")");
        $stmt->execute($chunk);
        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cache[$row['item_key']] = $row;
            $found[$row['item_key']] = true;
        }
        foreach ($chunk as $key) {
            if (!isset($found[$key])) {
                $cache[$key] = false;
            }
        }
    }
}
function idle_notice_cleanup(): void
{
    global $pdo;
    $last = $pdo->query("SELECT changed_at FROM idle_notice_state WHERE item_key = '_cleanup'")->fetchColumn();
    if ($last !== false && time() - (int) $last < 86400) {
        return;
    }
    $pdo->prepare("INSERT INTO idle_notice_state (item_key,changed_at) VALUES ('_cleanup',?) ON DUPLICATE KEY UPDATE changed_at = VALUES(changed_at)")->execute([time()]);
    $ids = [];
    foreach ($pdo->query("SELECT item_key FROM idle_notice_state WHERE item_key LIKE 'inv:%'")->fetchAll(PDO::FETCH_COLUMN) as $key) {
        $ids[substr($key, 4)] = $key;
    }
    foreach (array_chunk(array_keys($ids), 500) as $chunk) {
        $stmt = $pdo->prepare("SELECT id_invoice FROM invoice WHERE id_invoice IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") AND Status NOT IN ('removebyadmin', 'removeTime', 'removevolume', 'removebyuser', 'Unsuccessful')");
        $stmt->execute($chunk);
        $live = array_flip(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        foreach ($chunk as $id) {
            if (!isset($live[(string) $id])) {
                $pdo->prepare("DELETE FROM idle_notice_state WHERE item_key = ?")->execute([$ids[$id]]);
            }
        }
    }
}
function idle_notice_due(string $key, int $usedBytes, ?int $idleSinceTs = null): ?int
{
    global $pdo;
    $days = max(1, (int) config_get('setting', 'idle_notice_days', 7));
    $repeat = max(0, (int) config_get('setting', 'idle_notice_repeat', 0));
    $now = time();
    $cache = &idle_notice_cache();
    if (array_key_exists($key, $cache)) {
        $row = $cache[$key];
    } else {
        $row = $pdo->prepare("SELECT * FROM idle_notice_state WHERE item_key = ?");
        $row->execute([$key]);
        $row = $row->fetch(PDO::FETCH_ASSOC);
    }
    unset($cache[$key]);
    if (!$row) {
        $start = $idleSinceTs ? min($idleSinceTs, $now) : $now;
        $pdo->prepare("INSERT INTO idle_notice_state (item_key,last_bytes,changed_at) VALUES (?,?,?)")->execute([$key, $usedBytes, $start]);
        $row = ['last_bytes' => $usedBytes, 'changed_at' => $start, 'notice_at' => 0, 'notice_count' => 0];
    } elseif ($usedBytes > 0 && $usedBytes != (int) $row['last_bytes']) {
        $pdo->prepare("UPDATE idle_notice_state SET last_bytes = ?, changed_at = ?, notice_at = 0, notice_count = 0 WHERE item_key = ?")->execute([$usedBytes, $now, $key]);
        return null;
    } elseif ($usedBytes != (int) $row['last_bytes']) {
        $pdo->prepare("UPDATE idle_notice_state SET last_bytes = ? WHERE item_key = ?")->execute([$usedBytes, $key]);
    }
    $changedAt = $idleSinceTs !== null ? max((int) $row['changed_at'], min($idleSinceTs, $now)) : (int) $row['changed_at'];
    if ((int) $row['notice_count'] > 0 && $changedAt > (int) $row['notice_at']) {
        $pdo->prepare("UPDATE idle_notice_state SET notice_at = 0, notice_count = 0, changed_at = ? WHERE item_key = ?")->execute([$changedAt, $key]);
        $row['notice_count'] = 0;
    }
    $idleDays = intdiv($now - $changedAt, 86400);
    if ($idleDays < $days)
        return null;
    if ((int) $row['notice_count'] > 0) {
        if ($repeat == 0 || $now - (int) $row['notice_at'] < $repeat * 86400)
            return null;
    }
    return $idleDays;
}

function idle_notice_mark_sent(string $key): void
{
    global $pdo;
    $cache = &idle_notice_cache();
    unset($cache[$key]);
    $pdo->prepare("UPDATE idle_notice_state SET notice_at = ?, notice_count = notice_count + 1 WHERE item_key = ?")->execute([time(), $key]);
}

function idle_notice_restart(string $key, int $usedBytes): void
{
    global $pdo;
    $pdo->prepare("REPLACE INTO idle_notice_state (item_key,last_bytes,changed_at) VALUES (?,?,?)")->execute([$key, $usedBytes, time()]);
}

function idle_notice_text(array $lang, string $serviceName, int $idleDays, bool $withSupport): string
{
    $setting = config_all('setting');
    $n = $lang['users']['notify'];
    $text = sprintf($n['idleNotice'], $serviceName, $idleDays);
    $support = trim((string) ($setting['id_support'] ?? ''));
    if ($withSupport && $support !== '') {
        $text .= sprintf($n['idleNoticeSupport'], '@' . ltrim($support, '@'));
    }
    return $text . $n['idleNoticeNote'];
}
