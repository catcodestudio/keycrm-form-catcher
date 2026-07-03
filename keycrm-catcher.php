<?php
/**
 * KeyCRM Form Catcher — universal relay for static landings
 *
 * Приймає POST (form-encoded або JSON) з будь-якої HTML-форми
 * і створює лід у KeyCRM. API-ключ живе тільки тут, на сервері.
 *
 * (c) CatCode — https://catcode.com.ua
 */

// ======================= КОНФІГ =======================

// API-ключ KeyCRM (Налаштування → API)
const KEYCRM_API_KEY = 'PUT_YOUR_KEYCRM_API_KEY_HERE';

// Режим: 'order' — створює замовлення (працює одразу, навіть у тріалі)
//        'card'  — створює картку ліда у воронці (потребує існуючу воронку + PIPELINE_ID)
const KEYCRM_MODE = 'order';

// Для режиму 'card': ID воронки і джерела у KeyCRM
const KEYCRM_PIPELINE_ID = 0;
const KEYCRM_SOURCE_ID   = 0; // 0 = не передавати (для order буде використано SOURCE_NAME)

// Для режиму 'order': назва джерела (створиться автоматично, якщо нема)
const KEYCRM_SOURCE_NAME = 'Website Form';

// Дозволені Origin'и. Порожній масив = приймати з будь-якого origin.
// Приклад: ['https://mysite.com', 'https://www.mysite.com']
const KEYCRM_ALLOWED_ORIGINS = [];

// Rate-limit: максимум заявок з одного IP за годину
const KEYCRM_RATE_LIMIT = 10;

// Файл-лог (шлях або '' щоб вимкнути). Пишуться і успіхи, і помилки.
const KEYCRM_LOG_FILE = '';

// ======================================================

const KEYCRM_API_BASE = 'https://openapi.keycrm.app/v1';

kfc_send_cors_headers();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    kfc_respond(false, 'Only POST is allowed', 405);
}

// --- Origin check ---
if (!empty(KEYCRM_ALLOWED_ORIGINS)) {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && !in_array($origin, KEYCRM_ALLOWED_ORIGINS, true)) {
        kfc_log('Blocked origin: ' . $origin);
        kfc_respond(false, 'Origin not allowed', 403);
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

$field = static function ($key) use ($data) {
    $value = $data[$key] ?? '';
    return is_string($value) ? trim($value) : '';
};

// --- Honeypot: боти заповнюють "website" → тихий фейковий success ---
if ($field('website') !== '') {
    kfc_log('Honeypot triggered, IP ' . kfc_client_ip());
    kfc_respond(true);
}

// --- Rate limit по IP ---
if (!kfc_rate_limit_ok(kfc_client_ip())) {
    kfc_log('Rate limit hit, IP ' . kfc_client_ip());
    kfc_respond(false, 'Забагато заявок. Спробуйте пізніше.', 429);
}

// --- Валідація ---
$name    = $field('name');
$phone   = $field('phone');
$email   = $field('email');
$comment = $field('comment');
$product = $field('product');
$pageUrl = $field('page_url');

if ($phone === '' && $email === '') {
    kfc_respond(false, 'Вкажіть телефон або email', 422);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    kfc_respond(false, 'Некоректний email', 422);
}

// --- Коментар менеджеру: comment + product + сторінка + referrer + UTM ---
$commentLines = [];
if ($comment !== '') {
    $commentLines[] = $comment;
}
if ($product !== '') {
    $commentLines[] = 'Товар/послуга: ' . $product;
}
if ($pageUrl !== '') {
    $commentLines[] = 'Сторінка: ' . $pageUrl;
}
$referrer = $field('referrer');
if ($referrer !== '') {
    $commentLines[] = 'Referrer: ' . $referrer;
}
// Стандартні UTM їдуть структуровано (аналітика KeyCRM): в order — об'єктом
// marketing, у card — top-level полями. Нестандартні utm_* — текстом у коментар.
$utmStandard = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];
$marketing = [];
$utmLines = [];
foreach ($data as $key => $value) {
    if (strpos($key, 'utm_') === 0 && is_string($value) && trim($value) !== '') {
        if (in_array($key, $utmStandard, true)) {
            $marketing[$key] = trim($value);
        } else {
            $utmLines[] = $key . ': ' . trim($value);
        }
    }
}
if (!empty($utmLines)) {
    $commentLines[] = "UTM:\n" . implode("\n", $utmLines);
}
$managerComment = implode("\n", $commentLines);

// --- Payload під обраний режим ---
if (KEYCRM_MODE === 'card') {
    if (KEYCRM_PIPELINE_ID <= 0) {
        kfc_log('CONFIG ERROR: KEYCRM_MODE=card, але KEYCRM_PIPELINE_ID не задано');
        kfc_respond(false, 'Форма тимчасово недоступна', 500);
    }
    $endpoint = '/pipelines/cards';
    $payload = [
        'title'       => $name !== '' ? 'Заявка: ' . $name : 'Заявка з сайту',
        'pipeline_id' => KEYCRM_PIPELINE_ID,
        'contact'     => array_filter([
            'full_name' => $name,
            'phone'     => $phone,
            'email'     => $email,
        ], static function ($v) { return $v !== ''; }),
    ];
    if (KEYCRM_SOURCE_ID > 0) {
        $payload['source_id'] = KEYCRM_SOURCE_ID;
    }
    if ($managerComment !== '') {
        $payload['manager_comment'] = $managerComment;
    }
    // Card endpoint accepts standard UTM as top-level fields (KeyCRM analytics).
    foreach ($marketing as $utmKey => $utmValue) {
        $payload[$utmKey] = $utmValue;
    }
} else { // order
    $endpoint = '/order';
    $payload = [
        'buyer' => array_filter([
            'full_name' => $name !== '' ? $name : 'Заявка з сайту',
            'phone'     => $phone,
            'email'     => $email,
        ], static function ($v) { return $v !== ''; }),
    ];
    if (KEYCRM_SOURCE_ID > 0) {
        $payload['source_id'] = KEYCRM_SOURCE_ID;
    } else {
        $payload['source_name'] = KEYCRM_SOURCE_NAME;
    }
    if ($managerComment !== '') {
        $payload['manager_comment'] = $managerComment;
    }
    if (!empty($marketing)) {
        $payload['marketing'] = $marketing;
    }
    if ($product !== '') {
        $payload['products'] = [[
            'sku'      => '',
            'name'     => $product,
            'price'    => 0,
            'quantity' => 1,
        ]];
    }
}

// --- Запит до KeyCRM ---
list($httpCode, $body, $curlError) = kfc_api_post($endpoint, $payload);

if ($curlError !== '') {
    kfc_log('cURL error: ' . $curlError);
    kfc_respond(false, 'Не вдалося відправити заявку. Спробуйте пізніше.', 502);
}

if ($httpCode >= 200 && $httpCode < 300) {
    $response = json_decode($body, true);
    $id = is_array($response) && isset($response['id']) ? $response['id'] : null;
    kfc_log('OK ' . KEYCRM_MODE . ' created' . ($id !== null ? ', id=' . $id : '') . ', IP ' . kfc_client_ip());
    kfc_respond(true);
}

// Людські повідомлення для типових помилок конфігурації
$apiMessage = '';
$decodedBody = json_decode($body, true);
if (is_array($decodedBody) && isset($decodedBody['message'])) {
    $apiMessage = (string) $decodedBody['message'];
}

if ($httpCode === 401) {
    kfc_log('CONFIG ERROR: невірний KEYCRM_API_KEY (HTTP 401)');
} elseif (stripos($apiMessage, 'Pipeline is not exist') !== false) {
    kfc_log('CONFIG ERROR: воронка не існує — створіть воронку в KeyCRM і впишіть її ID у KEYCRM_PIPELINE_ID, або перемкніть KEYCRM_MODE на \'order\' (HTTP ' . $httpCode . ')');
} else {
    kfc_log('API ERROR HTTP ' . $httpCode . ': ' . substr($body, 0, 500));
}

kfc_respond(false, 'Не вдалося відправити заявку. Спробуйте пізніше.', 502);

// ===================== ФУНКЦІЇ =====================

function kfc_send_cors_headers()
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (empty(KEYCRM_ALLOWED_ORIGINS)) {
        header('Access-Control-Allow-Origin: *');
    } elseif ($origin !== '' && in_array($origin, KEYCRM_ALLOWED_ORIGINS, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}

function kfc_respond($ok, $error = '', $httpCode = 200)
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

function kfc_client_ip()
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/**
 * Простий файловий rate-limit: не більше KEYCRM_RATE_LIMIT заявок/год з одного IP.
 */
function kfc_rate_limit_ok($ip)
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

function kfc_api_post($endpoint, array $payload)
{
    $ch = curl_init(KEYCRM_API_BASE . $endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . KEYCRM_API_KEY,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
    ]);
    $body = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = $body === false ? curl_error($ch) : '';
    curl_close($ch);
    return [$httpCode, (string) $body, $curlError];
}

function kfc_log($message)
{
    if (KEYCRM_LOG_FILE === '') {
        return;
    }
    @file_put_contents(
        KEYCRM_LOG_FILE,
        '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}
