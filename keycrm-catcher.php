<?php
/**
 * KeyCRM Form Catcher — universal relay for forms
 *
 * Приймає POST (form-encoded або JSON) з будь-якої HTML-форми і створює заявку
 * в KeyCRM. API-ключ живе тільки тут, на сервері. Додатково дублює заявку
 * на email і в Telegram.
 *
 * Може працювати як бібліотека: визначте KEYCRM_CATCHER_LIBRARY перед include —
 * HTTP-обробка не запуститься, будуть доступні функції kfc_process() і kfc_*().
 * Так працює WP/CF7-адаптер (папка wordpress/).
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

defined('KEYCRM_API_BASE') || define('KEYCRM_API_BASE', 'https://openapi.keycrm.app/v1');

// Підписи полів у листі/повідомленні Telegram.
if (!isset($GLOBALS['kfc_labels'])) {
    $GLOBALS['kfc_labels'] = [
        'type'     => 'Тип заявки',
        'name'     => 'Ім\'я',
        'phone'    => 'Телефон',
        'email'    => 'E-mail',
        'comment'  => 'Коментар',
        'product'  => 'Товар',
        'sku'      => 'Артикул',
        'page_url' => 'Сторінка',
        'referrer' => 'Referrer',
    ];
}

if (!defined('KEYCRM_CATCHER_LIBRARY')) {
    kfc_handle_request();
}

// ===================== HTTP-ЕНТРІПОЙНТ =====================

/**
 * Обробка HTTP-запиту до relay (standalone-режим).
 */
function kfc_handle_request()
{
    kfc_send_cors_headers();

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        kfc_respond(false, 'Only POST is allowed', 405);
    }

    // --- Origin check ---
    $allowed = kfc_allowed_origins();
    if (!empty($allowed)) {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && !in_array($origin, $allowed, true)) {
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

    // --- Honeypot: боти заповнюють "website" → тихий фейковий success ---
    if (kfc_field($data, 'website') !== '') {
        kfc_log('Honeypot triggered, IP ' . kfc_client_ip());
        kfc_respond(true);
    }

    // --- Rate limit по IP ---
    if (!kfc_rate_limit_ok(kfc_client_ip())) {
        kfc_log('Rate limit hit, IP ' . kfc_client_ip());
        kfc_respond(false, 'Забагато заявок. Спробуйте пізніше.', 429);
    }

    $result = kfc_process($data);

    if (!$result['ok']) {
        kfc_respond(false, $result['error'], $result['http_code'] > 0 ? 502 : 422);
    }

    kfc_respond(true);
}

// ===================== ЯДРО =====================

/**
 * Повний цикл: валідація → KeyCRM → дублі (email, Telegram).
 *
 * @param array $data сирі поля форми
 * @return array{ok:bool, duplicate:bool, error:string, http_code:int, crm_id:string,
 *               lead:array, crm:array, mail:array, telegram:array}
 */
function kfc_process(array $data)
{
    $lead = kfc_build_lead($data);

    $validation = kfc_validate($lead);
    if ($validation !== '') {
        return [
            'ok'        => false,
            'duplicate' => false,
            'error'     => $validation,
            'http_code' => 0,
            'crm_id'    => '',
            'lead'      => $lead,
            'crm'       => [],
            'mail'      => [],
            'telegram'  => [],
        ];
    }

    // Подвійний сабміт (дабл-клік, ретрай ajax, повтор форми) не має створювати
    // другу заявку в CRM і другий лист менеджеру.
    if (kfc_is_duplicate($lead)) {
        kfc_log('Duplicate submission skipped, hash ' . kfc_lead_hash($lead));

        return [
            'ok'        => true,
            'duplicate' => true,
            'error'     => '',
            'http_code' => 0,
            'crm_id'    => '',
            'lead'      => $lead,
            'crm'       => ['ok' => true, 'http_code' => 0, 'crm_id' => '', 'error' => '', 'payload' => [], 'body' => ''],
            'mail'      => ['sent' => false, 'skipped' => true, 'to' => [], 'error' => ''],
            'telegram'  => ['sent' => false, 'skipped' => true, 'error' => ''],
        ];
    }

    $crm = kfc_send_to_crm($lead);

    // Дублі йдуть незалежно від відповіді CRM — заявка не має губитися.
    $mail = kfc_notify_email($lead);
    $telegram = kfc_notify_telegram($lead);

    if ($crm['ok']) {
        kfc_log(sprintf(
            'OK %s created%s, IP %s',
            KEYCRM_MODE,
            $crm['crm_id'] !== '' ? ', id=' . $crm['crm_id'] : '',
            kfc_client_ip()
        ));
    } else {
        kfc_log_crm_error($crm);
    }

    if ($mail['sent'] === false && $mail['skipped'] === false) {
        kfc_log('Email notify FAILED: ' . $mail['error']);
    }
    if ($telegram['sent'] === false && $telegram['skipped'] === false) {
        kfc_log('Telegram notify FAILED: ' . $telegram['error']);
    }

    return [
        'ok'        => $crm['ok'],
        'duplicate' => false,
        'error'     => $crm['ok'] ? '' : 'Не вдалося відправити заявку. Спробуйте пізніше.',
        'http_code' => $crm['http_code'],
        'crm_id'    => $crm['crm_id'],
        'lead'      => $lead,
        'crm'       => $crm,
        'mail'      => $mail,
        'telegram'  => $telegram,
    ];
}

/**
 * Нормалізує сирі поля форми у структуру заявки.
 *
 * Розпізнає: name, phone, email, comment, type (тип заявки / яку кнопку натиснув
 * клієнт), product, product_sku, product_price, page_url, referrer, utm_*.
 * Усі інші непорожні поля потрапляють у 'extra' і йдуть у коментар.
 */
function kfc_build_lead(array $data)
{
    $known = [
        'name', 'phone', 'email', 'comment', 'type', 'product', 'product_sku',
        'product_price', 'page_url', 'referrer', 'website',
    ];

    $lead = [
        'name'          => kfc_field($data, 'name'),
        'phone'         => kfc_field($data, 'phone'),
        'email'         => kfc_field($data, 'email'),
        'comment'       => kfc_field($data, 'comment'),
        'type'          => kfc_field($data, 'type'),
        'product'       => kfc_field($data, 'product'),
        'product_sku'   => kfc_field($data, 'product_sku'),
        'product_price' => (float) kfc_field($data, 'product_price'),
        'page_url'      => kfc_field($data, 'page_url'),
        'referrer'      => kfc_field($data, 'referrer'),
        'marketing'     => [],
        'extra'         => [],
    ];

    $utmStandard = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    foreach ($data as $key => $value) {
        if (!is_string($value) && !is_numeric($value)) {
            continue;
        }
        $value = trim((string) $value);
        if ($value === '' || in_array($key, $known, true)) {
            continue;
        }
        if (strpos($key, 'utm_') === 0) {
            if (in_array($key, $utmStandard, true)) {
                $lead['marketing'][$key] = $value;
            } else {
                $lead['extra'][$key] = $value;
            }
            continue;
        }
        $lead['extra'][$key] = $value;
    }

    $lead['comment_text'] = kfc_manager_comment($lead);

    return $lead;
}

function kfc_validate(array $lead)
{
    if ($lead['phone'] === '' && $lead['email'] === '') {
        return 'Вкажіть телефон або email';
    }
    if ($lead['email'] !== '' && !filter_var($lead['email'], FILTER_VALIDATE_EMAIL)) {
        return 'Некоректний email';
    }

    return '';
}

/**
 * Коментар менеджеру: тип заявки, коментар клієнта, товар, сторінка, інші поля.
 */
function kfc_manager_comment(array $lead)
{
    $labels = $GLOBALS['kfc_labels'];
    $lines = [];

    if ($lead['type'] !== '') {
        $lines[] = $labels['type'] . ': ' . $lead['type'];
    }
    if ($lead['comment'] !== '') {
        $lines[] = $labels['comment'] . ': ' . $lead['comment'];
    }
    if ($lead['product'] !== '') {
        $product = $labels['product'] . ': ' . $lead['product'];
        if ($lead['product_sku'] !== '') {
            $product .= ' (' . $labels['sku'] . ': ' . $lead['product_sku'] . ')';
        }
        $lines[] = $product;
    }
    foreach ($lead['extra'] as $key => $value) {
        $lines[] = $key . ': ' . $value;
    }
    if ($lead['page_url'] !== '') {
        $lines[] = $labels['page_url'] . ': ' . $lead['page_url'];
    }
    if ($lead['referrer'] !== '') {
        $lines[] = $labels['referrer'] . ': ' . $lead['referrer'];
    }

    return implode("\n", $lines);
}

/**
 * Пари «підпис → значення» для листа і Telegram.
 */
function kfc_lead_fields(array $lead)
{
    $labels = $GLOBALS['kfc_labels'];
    $fields = [];

    if ($lead['type'] !== '') {
        $fields[$labels['type']] = $lead['type'];
    }
    if ($lead['name'] !== '') {
        $fields[$labels['name']] = $lead['name'];
    }
    if ($lead['phone'] !== '') {
        $fields[$labels['phone']] = $lead['phone'];
    }
    if ($lead['email'] !== '') {
        $fields[$labels['email']] = $lead['email'];
    }
    if ($lead['comment'] !== '') {
        $fields[$labels['comment']] = $lead['comment'];
    }
    if ($lead['product'] !== '') {
        $fields[$labels['product']] = $lead['product'];
    }
    if ($lead['product_sku'] !== '') {
        $fields[$labels['sku']] = $lead['product_sku'];
    }
    foreach ($lead['extra'] as $key => $value) {
        $fields[$key] = $value;
    }
    foreach ($lead['marketing'] as $key => $value) {
        $fields[$key] = $value;
    }
    if ($lead['page_url'] !== '') {
        $fields[$labels['page_url']] = $lead['page_url'];
    }

    return $fields;
}

/**
 * Створює заявку в KeyCRM.
 *
 * @return array{ok:bool, http_code:int, crm_id:string, error:string, payload:array, body:string}
 */
function kfc_send_to_crm(array $lead)
{
    $apiKey = trim(KEYCRM_API_KEY);

    if ($apiKey === '' || $apiKey === 'PUT_YOUR_KEYCRM_API_KEY_HERE') {
        kfc_log('CONFIG ERROR: KEYCRM_API_KEY не заданий');

        return [
            'ok'        => false,
            'http_code' => 0,
            'crm_id'    => '',
            'error'     => 'Не задано API-ключ KeyCRM',
            'payload'   => [],
            'body'      => '',
        ];
    }

    if (KEYCRM_MODE === 'card') {
        if ((int) KEYCRM_PIPELINE_ID <= 0) {
            kfc_log('CONFIG ERROR: KEYCRM_MODE=card, але KEYCRM_PIPELINE_ID не задано');

            return [
                'ok'        => false,
                'http_code' => 0,
                'crm_id'    => '',
                'error'     => 'Не задано KEYCRM_PIPELINE_ID',
                'payload'   => [],
                'body'      => '',
            ];
        }

        $endpoint = '/pipelines/cards';
        $title = $lead['type'] !== '' ? $lead['type'] : 'Заявка з сайту';
        if ($lead['name'] !== '') {
            $title .= ' — ' . $lead['name'];
        }

        $payload = [
            'title'       => $title,
            'pipeline_id' => (int) KEYCRM_PIPELINE_ID,
            'contact'     => array_filter([
                'full_name' => $lead['name'],
                'phone'     => $lead['phone'],
                'email'     => $lead['email'],
            ], static function ($v) { return $v !== ''; }),
        ];

        if ((int) KEYCRM_SOURCE_ID > 0) {
            $payload['source_id'] = (int) KEYCRM_SOURCE_ID;
        }
        if ($lead['comment_text'] !== '') {
            $payload['manager_comment'] = $lead['comment_text'];
        }
        // Card endpoint accepts standard UTM as top-level fields (KeyCRM analytics).
        foreach ($lead['marketing'] as $utmKey => $utmValue) {
            $payload[$utmKey] = $utmValue;
        }
    } else {
        $endpoint = '/order';
        $payload = [
            'buyer' => array_filter([
                'full_name' => $lead['name'] !== '' ? $lead['name'] : 'Заявка з сайту',
                'phone'     => $lead['phone'],
                'email'     => $lead['email'],
            ], static function ($v) { return $v !== ''; }),
        ];

        if ((int) KEYCRM_SOURCE_ID > 0) {
            $payload['source_id'] = (int) KEYCRM_SOURCE_ID;
        } else {
            $payload['source_name'] = KEYCRM_SOURCE_NAME;
        }
        if ($lead['comment_text'] !== '') {
            $payload['manager_comment'] = $lead['comment_text'];
        }
        if (!empty($lead['marketing'])) {
            $payload['marketing'] = $lead['marketing'];
        }
        if ($lead['product'] !== '') {
            $payload['products'] = [[
                'sku'      => $lead['product_sku'],
                'name'     => $lead['product'],
                'price'    => $lead['product_price'],
                'quantity' => 1,
            ]];
        }
    }

    list($httpCode, $body, $curlError) = kfc_api_post($endpoint, $payload);

    if ($curlError !== '') {
        return [
            'ok'        => false,
            'http_code' => 0,
            'crm_id'    => '',
            'error'     => $curlError,
            'payload'   => $payload,
            'body'      => '',
        ];
    }

    $decoded = json_decode($body, true);
    $crmId = is_array($decoded) && isset($decoded['id']) ? (string) $decoded['id'] : '';
    $ok = $httpCode >= 200 && $httpCode < 300;
    $error = '';

    if (!$ok) {
        $error = is_array($decoded) && isset($decoded['message'])
            ? (string) $decoded['message']
            : 'HTTP ' . $httpCode;
    }

    return [
        'ok'        => $ok,
        'http_code' => $httpCode,
        'crm_id'    => $crmId,
        'error'     => $error,
        'payload'   => $payload,
        'body'      => $body,
    ];
}

/**
 * Email-дубль заявки.
 *
 * @return array{sent:bool, skipped:bool, to:array, error:string}
 */
function kfc_notify_email(array $lead)
{
    $recipients = kfc_split_list(KEYCRM_NOTIFY_EMAILS);
    $recipients = array_values(array_filter($recipients, static function ($email) {
        return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
    }));

    if (empty($recipients)) {
        return ['sent' => false, 'skipped' => true, 'to' => [], 'error' => ''];
    }

    $subject = KEYCRM_MAIL_SUBJECT;
    if ($lead['type'] !== '') {
        $subject .= ': ' . $lead['type'];
    }

    $lines = [];
    foreach (kfc_lead_fields($lead) as $label => $value) {
        $lines[] = $label . ': ' . $value;
    }
    $body = implode("\r\n", $lines);

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ];
    if (KEYCRM_MAIL_FROM !== '') {
        $headers[] = 'From: ' . KEYCRM_MAIL_FROM;
    }
    if ($lead['email'] !== '') {
        $headers[] = 'Reply-To: ' . $lead['email'];
    }

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    // WordPress/CMS-хост може підмінити відправку через kfc_mail_callback.
    if (isset($GLOBALS['kfc_mail_callback']) && is_callable($GLOBALS['kfc_mail_callback'])) {
        $result = call_user_func($GLOBALS['kfc_mail_callback'], $recipients, $subject, $body, $headers);

        return [
            'sent'    => !empty($result['sent']),
            'skipped' => false,
            'to'      => $recipients,
            'error'   => isset($result['error']) ? (string) $result['error'] : '',
        ];
    }

    $sent = true;
    foreach ($recipients as $recipient) {
        if (!@mail($recipient, $encodedSubject, $body, implode("\r\n", $headers))) {
            $sent = false;
        }
    }

    return [
        'sent'    => $sent,
        'skipped' => false,
        'to'      => $recipients,
        'error'   => $sent ? '' : 'mail() returned false',
    ];
}

/**
 * Telegram-дубль заявки.
 *
 * @return array{sent:bool, skipped:bool, error:string}
 */
function kfc_notify_telegram(array $lead)
{
    $token = trim(KEYCRM_TG_TOKEN);
    $chats = kfc_split_list(KEYCRM_TG_CHATS);

    if ($token === '' || empty($chats)) {
        return ['sent' => false, 'skipped' => true, 'error' => ''];
    }

    $lines = [];
    $title = $lead['type'] !== '' ? $lead['type'] : 'Нова заявка з сайту';
    $lines[] = '<b>' . kfc_esc($title) . '</b>';

    foreach (kfc_lead_fields($lead) as $label => $value) {
        if ($label === $GLOBALS['kfc_labels']['type']) {
            continue; // вже в заголовку
        }
        $lines[] = '<b>' . kfc_esc($label) . ':</b> ' . kfc_esc($value);
    }

    return kfc_telegram_broadcast(implode("\n", $lines), $token, $chats);
}

/**
 * @param string       $text  HTML-повідомлення
 * @param string|null  $token
 * @param array|null   $chats
 * @return array{sent:bool, skipped:bool, error:string}
 */
function kfc_telegram_broadcast($text, $token = null, $chats = null)
{
    $token = $token === null ? trim(KEYCRM_TG_TOKEN) : $token;
    $chats = $chats === null ? kfc_split_list(KEYCRM_TG_CHATS) : $chats;

    if ($token === '' || empty($chats)) {
        return ['sent' => false, 'skipped' => true, 'error' => 'no token/chat'];
    }

    $sent = true;
    $errors = [];

    foreach ($chats as $chat) {
        $threadId = 0;
        if (preg_match('/^(-?\d+):(\d+)$/', $chat, $m)) {
            $chat = $m[1];
            $threadId = (int) $m[2];
        }

        $payload = [
            'chat_id'                  => $chat,
            'text'                     => $text,
            'parse_mode'               => 'HTML',
            'disable_web_page_preview' => true,
        ];
        if ($threadId > 0) {
            $payload['message_thread_id'] = $threadId;
        }

        list($code, $body, $curlError) = kfc_http_post_json(
            'https://api.telegram.org/bot' . $token . '/sendMessage',
            $payload
        );

        $decoded = json_decode($body, true);
        if ($curlError === '' && $code >= 200 && $code < 300 && is_array($decoded) && !empty($decoded['ok'])) {
            continue;
        }

        $sent = false;
        $errors[] = $chat . ': ' . ($curlError !== ''
            ? $curlError
            : (is_array($decoded) && isset($decoded['description']) ? $decoded['description'] : 'HTTP ' . $code));
    }

    return ['sent' => $sent, 'skipped' => false, 'error' => implode('; ', $errors)];
}

// ===================== ДОПОМІЖНЕ =====================

/**
 * Відбиток заявки — за ним ловимо повторний сабміт того самого вмісту.
 */
function kfc_lead_hash(array $lead)
{
    $parts = [
        $lead['type'], $lead['name'], $lead['phone'], $lead['email'],
        $lead['comment'], $lead['product'], $lead['product_sku'], $lead['page_url'],
    ];

    return md5(implode('|', $parts));
}

/**
 * Чи це повтор заявки у вікні KEYCRM_DEDUPE_WINDOW.
 *
 * Хост-CMS може підставити власне сховище через $GLOBALS['kfc_dedupe_callback']
 * (WP робить це атомарним INSERT IGNORE у wp_options).
 */
function kfc_is_duplicate(array $lead)
{
    $window = (int) KEYCRM_DEDUPE_WINDOW;

    if ($window <= 0) {
        return false;
    }

    $hash = kfc_lead_hash($lead);

    if (isset($GLOBALS['kfc_dedupe_callback']) && is_callable($GLOBALS['kfc_dedupe_callback'])) {
        return (bool) call_user_func($GLOBALS['kfc_dedupe_callback'], $hash, $window);
    }

    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'keycrm_dup_' . $hash . '.lock';

    if (is_file($file) && (time() - (int) @filemtime($file)) < $window) {
        return true;
    }

    @file_put_contents($file, (string) time(), LOCK_EX);
    @touch($file);

    return false;
}

function kfc_field(array $data, $key)
{
    $value = $data[$key] ?? '';

    if (is_array($value)) {
        $value = implode(', ', array_filter($value, 'is_scalar'));
    }

    return is_scalar($value) ? trim((string) $value) : '';
}

function kfc_split_list($raw)
{
    $parts = preg_split('/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);

    return array_values(array_map('trim', (array) $parts));
}

function kfc_allowed_origins()
{
    return kfc_split_list(KEYCRM_ALLOWED_ORIGINS);
}

function kfc_esc($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function kfc_send_cors_headers()
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = kfc_allowed_origins();

    if (empty($allowed)) {
        header('Access-Control-Allow-Origin: *');
    } elseif ($origin !== '' && in_array($origin, $allowed, true)) {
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
    return kfc_http_post_json(KEYCRM_API_BASE . $endpoint, $payload, [
        'Authorization: Bearer ' . KEYCRM_API_KEY,
    ]);
}

/**
 * @return array{0:int, 1:string, 2:string} [httpCode, body, curlError]
 */
function kfc_http_post_json($url, array $payload, array $extraHeaders = [])
{
    $headers = array_merge([
        'Content-Type: application/json',
        'Accept: application/json',
    ], $extraHeaders);

    // Хост-CMS може мати власний HTTP-клієнт (наприклад wp_remote_post).
    if (isset($GLOBALS['kfc_http_callback']) && is_callable($GLOBALS['kfc_http_callback'])) {
        return call_user_func($GLOBALS['kfc_http_callback'], $url, $payload, $headers);
    }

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
 * Людські повідомлення для типових помилок конфігурації.
 */
function kfc_log_crm_error(array $crm)
{
    if ($crm['http_code'] === 401) {
        kfc_log('CONFIG ERROR: невірний KEYCRM_API_KEY (HTTP 401)');

        return;
    }

    if (stripos($crm['error'], 'Pipeline is not exist') !== false) {
        kfc_log('CONFIG ERROR: воронка не існує — створіть воронку в KeyCRM і впишіть її ID у '
            . 'KEYCRM_PIPELINE_ID, або перемкніть KEYCRM_MODE на \'order\' (HTTP ' . $crm['http_code'] . ')');

        return;
    }

    kfc_log('API ERROR HTTP ' . $crm['http_code'] . ': ' . substr($crm['body'], 0, 500));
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
