<?php
declare(strict_types=1);

define('SM_ROOT', dirname(__DIR__));
date_default_timezone_set('Asia/Tehran');

$configFile = SM_ROOT . '/config.php';
if (!is_file($configFile)) {
    $installUrl = '/install.php';
    http_response_code(503);
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>راه‌اندازی فروشگاه</title><body style="font-family:Tahoma,sans-serif;background:#f4f7f3;padding:30px"><main style="max-width:640px;margin:8vh auto;background:white;border-radius:18px;padding:28px;line-height:2"><h1>راه‌اندازی SuperMarket</h1><p>برای شروع، اطلاعات پایگاه داده را در صفحهٔ نصب وارد کنید.</p><a href="' . $installUrl . '">رفتن به صفحهٔ نصب</a></main></body></html>';
    exit;
}
$config = require $configFile;
if (!is_array($config) || empty($config['db']['name']) || empty($config['db']['user'])) {
    http_response_code(500);
    exit('تنظیمات پایگاه داده کامل نیست.');
}

$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_name('sm_php_session');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => ((string)($config['app']['base_path'] ?? '') !== '' ? (string)$config['app']['base_path'] : '/'),
    'domain' => '',
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
]);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

try {
    $dsn = 'mysql:host=' . $config['db']['host'] . ';dbname=' . $config['db']['name'] . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    // تهران UTC+03:30؛ برای هماهنگی بازهٔ تخفیف و زمان سفارش.
    $pdo->exec("SET time_zone = '+03:30'");
} catch (Throwable $e) {
    error_log('SuperMarket database connection failed: ' . $e->getMessage());
    http_response_code(503);
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>اتصال به پایگاه داده</title><body style="font-family:Tahoma,sans-serif;background:#f4f7f3;padding:30px"><main style="max-width:640px;margin:8vh auto;background:white;border-radius:18px;padding:28px;line-height:2"><h1>اتصال به پایگاه داده برقرار نشد</h1><p>نام پایگاه داده، نام کاربری و رمز را در cPanel بررسی کنید. اگر اطلاعات درست است، از پشتیبانی هاست بخواهید وضعیت MySQL و افزونهٔ PDO MySQL را بررسی کند.</p></main></body></html>';
    exit;
}

require_once SM_ROOT . '/includes/functions.php';
require_once SM_ROOT . '/includes/content.php';
try { ensure_content_schema(); } catch (Throwable $e) { error_log('SuperMarket content schema initialization failed: ' . $e->getMessage()); }
