<?php

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

require __DIR__ . '/../../config.php';
require __DIR__ . '/../../function.php';

date_default_timezone_set('Asia/Tehran');

$panelLanguages = ['fa' => 'فارسی', 'en' => 'English', 'ru' => 'Русский', 'zh' => '中文'];
$panelLang = $_GET['lang'] ?? $_COOKIE['panel_lang'] ?? 'fa';
if (!is_string($panelLang) || !isset($panelLanguages[$panelLang])) {
    $panelLang = 'fa';
}
if (isset($_GET['lang'])) {
    setcookie('panel_lang', $panelLang, ['expires' => time() + 31536000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
}
$textbotlang = languagechange(null, $panelLang);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/helpers.php';
