<?php
/**
 * KeyCRM Form Catcher — relay для статичних лендінгів.
 *
 * Приймає POST (form-encoded або JSON) з будь-якої HTML-форми і створює заявку
 * в KeyCRM. API-ключ живе тільки тут, на сервері. Додатково дублює заявку
 * на email і в Telegram.
 *
 * Логіка заявки — у keycrm-core.php поруч; цей файл дає конфіг, HTTP-вхід
 * і транспорти (cURL, mail(), файлові локи, файловий лог).
 *
 * Може працювати як бібліотека: визначте KEYCRM_CATCHER_LIBRARY перед include —
 * HTTP-обробка не запуститься, будуть доступні функції catcode_kfc_process() і catcode_kfc_*().
 *
 * (c) CatCode — https://catcode.com.ua
 *
 * @version 1.2.0
 */

// ======================= КОНФІГ =======================
// Кожна константа під defined()-гардом: можна перевизначити ззовні
// (наприклад у keycrm-config.php поруч або з коду CMS до include).

if (is_file(__DIR__ . '/keycrm-config.php')) {
    require_once __DIR__ . '/keycrm-config.php';
}

// API-ключ KeyCRM (Налаштування → API)
defined('KEYCRM_API_KEY') || define('KEYCRM_API_KEY', 'PUT_YOUR_KEYCRM_API_KEY_HERE');

// Режим: 'order' — створює замовлення (працює одразу, навіть у тріалі)
//        'card'  — створює картку ліда у воронці (потребує існуючу воронку + PIPELINE_ID)
defined('KEYCRM_MODE') || define('KEYCRM_MODE', 'order');

// Для режиму 'card': ID воронки у KeyCRM
defined('KEYCRM_PIPELINE_ID') || define('KEYCRM_PIPELINE_ID', 0);

// ID джерела з довідника KeyCRM (GET /v1/order/source). 0 = не передавати.
defined('KEYCRM_SOURCE_ID') || define('KEYCRM_SOURCE_ID', 0);

// Для режиму 'order' без SOURCE_ID: назва джерела (створиться автоматично).
defined('KEYCRM_SOURCE_NAME') || define('KEYCRM_SOURCE_NAME', 'Website Form');

// Дозволені Origin'и через кому. Порожньо = приймати з будь-якого origin.
defined('KEYCRM_ALLOWED_ORIGINS') || define('KEYCRM_ALLOWED_ORIGINS', '');

// Rate-limit: максимум заявок з одного IP за годину
defined('KEYCRM_RATE_LIMIT') || define('KEYCRM_RATE_LIMIT', 10);

// Вікно захисту від дубля, сек. Повторна заявка з тим самим вмістом у цьому
// вікні не створює другу заявку в CRM і не шле другий лист. 0 = вимкнути.
defined('KEYCRM_DEDUPE_WINDOW') || define('KEYCRM_DEDUPE_WINDOW', 300);

// Файл-лог (шлях або '' щоб вимкнути). Пишуться і успіхи, і помилки.
defined('KEYCRM_LOG_FILE') || define('KEYCRM_LOG_FILE', '');

// --- Дубль заявки на email (через mail()). Кілька адрес — через кому. ---
defined('KEYCRM_NOTIFY_EMAILS') || define('KEYCRM_NOTIFY_EMAILS', '');
defined('KEYCRM_MAIL_FROM') || define('KEYCRM_MAIL_FROM', '');
defined('KEYCRM_MAIL_SUBJECT') || define('KEYCRM_MAIL_SUBJECT', 'Нова заявка з сайту');

// --- Дубль заявки в Telegram. Кілька чатів — через кому.
//     Формат чату: -1001234567890 або -1001234567890:42 (тема форум-групи). ---
defined('KEYCRM_TG_TOKEN') || define('KEYCRM_TG_TOKEN', '');
defined('KEYCRM_TG_CHATS') || define('KEYCRM_TG_CHATS', '');

// ======================================================

// Ядро захищене WordPress-стилем guard'ом (`defined('ABSPATH') || exit`) — так
// вимагає wordpress.org. Поза WordPress цього маркера немає, тож relay оголошує
// його сам: для лендінга це просто константа зі шляхом до теки скрипта.
defined('ABSPATH') || define('ABSPATH', __DIR__ . '/');

require_once __DIR__ . '/keycrm-core.php';

// Транспорти цього середовища: cURL, mail(), файлові локи й лог.
$GLOBALS['catcode_kfc_http_callback']   = 'catcode_kfc_curl_post_json';
$GLOBALS['catcode_kfc_mail_callback']   = 'catcode_kfc_php_mail';
$GLOBALS['catcode_kfc_dedupe_callback'] = 'catcode_kfc_file_dedupe';
$GLOBALS['catcode_kfc_dedupe_release_callback'] = 'catcode_kfc_file_dedupe_release';
$GLOBALS['catcode_kfc_log_callback']    = 'catcode_kfc_file_log';

if (!defined('KEYCRM_CATCHER_LIBRARY')) {
    catcode_kfc_handle_request();
}

/**
 * Обробка HTTP-запиту до relay (standalone-режим).
 */
function catcode_kfc_handle_request()
{
    catcode_kfc_send_cors_headers();

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        catcode_kfc_respond(false, 'Only POST is allowed', 405);
    }

    // --- Origin check ---
    $allowed = catcode_kfc_allowed_origins();
    if (!empty($allowed)) {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && !in_array($origin, $allowed, true)) {
            catcode_kfc_log('Blocked origin: ' . $origin);
            catcode_kfc_respond(false, 'Origin not allowed', 403);
        }
    }

    // --- Input (form-encoded або JSON) ---
    $data = $_POST;
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (empty($data) && stripos($contentType, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }

    // --- Honeypot: боти заповнюють "website" → тихий фейковий success ---
    if (catcode_kfc_field($data, 'website') !== '') {
        catcode_kfc_log('Honeypot triggered');
        catcode_kfc_respond(true);
    }

    // --- Rate limit по IP ---
    if (!catcode_kfc_rate_limit_ok(catcode_kfc_client_ip())) {
        catcode_kfc_log('Rate limit hit');
        catcode_kfc_respond(false, 'Забагато заявок. Спробуйте пізніше.', 429);
    }

    $result = catcode_kfc_process($data);

    if (!$result['ok']) {
        catcode_kfc_respond(false, $result['error'], $result['http_code'] > 0 ? 502 : 422);
    }

    catcode_kfc_respond(true);
}

// ===================== ЯДРО =====================

/**
 * Повний цикл: валідація → KeyCRM → дублі (email, Telegram).
 *
 * @param array $data сирі поля форми
 * @return array{ok:bool, duplicate:bool, error:string, http_code:int, crm_id:string,
 *               lead:array, crm:array, mail:array, telegram:array}
 */

function catcode_kfc_allowed_origins()
{
    return catcode_kfc_split_list(KEYCRM_ALLOWED_ORIGINS);
}

function catcode_kfc_send_cors_headers()
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = catcode_kfc_allowed_origins();

    if (empty($allowed)) {
        header('Access-Control-Allow-Origin: *');
    } elseif ($origin !== '' && in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}

function catcode_kfc_respond($ok, $error = '', $httpCode = 200)
{
    http_response_code($ok ? 200 : $httpCode);
    header('Content-Type: application/json; charset=utf-8');
    $out = ['ok' => (bool) $ok];
    if (!$ok && $error !== '') {
        $out['error'] = $error;
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

function catcode_kfc_client_ip()
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/**
 * Простий файловий rate-limit: не більше KEYCRM_RATE_LIMIT заявок/год з одного IP.
 */

/**
 * Простий файловий rate-limit: не більше KEYCRM_RATE_LIMIT заявок/год з одного IP.
 */
function catcode_kfc_rate_limit_ok($ip)
{
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'keycrm_rl_' . md5($ip) . '.json';
    $now = time();
    $timestamps = [];
    if (is_file($file)) {
        $decoded = json_decode((string) file_get_contents($file), true);
        if (is_array($decoded)) {
            $timestamps = array_filter($decoded, static function ($t) use ($now) {
                return is_int($t) && ($now - $t) < 3600;
            });
        }
    }
    if (count($timestamps) >= KEYCRM_RATE_LIMIT) {
        return false;
    }
    $timestamps[] = $now;
    @file_put_contents($file, json_encode(array_values($timestamps)), LOCK_EX);

    return true;
}

/**
 * @return array{0:int, 1:string, 2:string} [httpCode, body, curlError]
 */
function catcode_kfc_curl_post_json($url, array $payload, array $headers)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $body = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = $body === false ? curl_error($ch) : '';
    curl_close($ch);

    return [$httpCode, (string) $body, $curlError];
}

/**
 * @return array{sent:bool, error:string}
 */
function catcode_kfc_php_mail(array $recipients, $subject, $body, array $headers)
{
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $sent = true;

    foreach ($recipients as $recipient) {
        if (!@mail($recipient, $encodedSubject, $body, implode("\r\n", $headers))) {
            $sent = false;
        }
    }

    return ['sent' => $sent, 'error' => $sent ? '' : 'mail() returned false'];
}

/**
 * Лок від дубля файлом у системному temp.
 */
function catcode_kfc_file_dedupe($hash, $window)
{
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'keycrm_dup_' . $hash . '.lock';

    if (is_file($file) && (time() - (int) @filemtime($file)) < (int) $window) {
        return true;
    }

    @file_put_contents($file, (string) time(), LOCK_EX);

    return false;
}

function catcode_kfc_file_dedupe_release($hash)
{
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'keycrm_dup_' . $hash . '.lock';

    if (is_file($file)) {
        @unlink($file);
    }
}

function catcode_kfc_file_log($message)
{
    if (KEYCRM_LOG_FILE === '') {
        return;
    }
    @file_put_contents(
        KEYCRM_LOG_FILE,
        '[' . gmdate('Y-m-d H:i:s') . '] ' . $message . ', IP ' . catcode_kfc_client_ip() . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}
