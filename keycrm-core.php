<?php
/**
 * KeyCRM Form Catcher — ядро.
 *
 * Збирає заявку з сирих полів форми, валідує, шле в KeyCRM і дублює
 * на email та в Telegram. Ввід-вивід (HTTP, пошта, локи, лог) ядро не робить
 * саме — його дає хост через $GLOBALS['catcode_kfc_*_callback']:
 *
 *   catcode_kfc_http_callback($url, $payload, $headers)   => [httpCode, body, error]
 *   catcode_kfc_mail_callback($to, $subject, $body, $hdr) => ['sent' => bool, 'error' => string]
 *   catcode_kfc_dedupe_callback($hash, $window)           => bool (true = дубль)
 *   catcode_kfc_dedupe_release_callback($hash)            => void (зняти лок)
 *   catcode_kfc_log_callback($message)                    => void
 *
 * Relay для лендінгів (keycrm-catcher.php) і плагін для WordPress підключають
 * це саме ядро й відрізняються лише транспортами.
 *
 * (c) CatCode — https://catcode.com.ua
 *
 * @version 1.2.0
 */

// Пряме звернення до файлу заборонене — ядро лише підключається.
defined('ABSPATH') || exit;

// ===== Налаштування, які читає ядро. Хост задає їх до include. =====

defined('KEYCRM_API_BASE') || define('KEYCRM_API_BASE', 'https://openapi.keycrm.app/v1');
defined('KEYCRM_API_KEY') || define('KEYCRM_API_KEY', '');
defined('KEYCRM_MODE') || define('KEYCRM_MODE', 'order');
defined('KEYCRM_PIPELINE_ID') || define('KEYCRM_PIPELINE_ID', 0);
defined('KEYCRM_SOURCE_ID') || define('KEYCRM_SOURCE_ID', 0);
defined('KEYCRM_SOURCE_NAME') || define('KEYCRM_SOURCE_NAME', 'Website Form');
defined('KEYCRM_DEDUPE_WINDOW') || define('KEYCRM_DEDUPE_WINDOW', 300);
defined('KEYCRM_NOTIFY_EMAILS') || define('KEYCRM_NOTIFY_EMAILS', '');
defined('KEYCRM_MAIL_FROM') || define('KEYCRM_MAIL_FROM', '');
defined('KEYCRM_MAIL_SUBJECT') || define('KEYCRM_MAIL_SUBJECT', 'Нова заявка з сайту');
defined('KEYCRM_TG_TOKEN') || define('KEYCRM_TG_TOKEN', '');
defined('KEYCRM_TG_CHATS') || define('KEYCRM_TG_CHATS', '');

// Підписи полів у листі/повідомленні Telegram.
if (!isset($GLOBALS['catcode_kfc_labels'])) {
    $GLOBALS['catcode_kfc_labels'] = [
        'type'     => 'Тип заявки',
        'name'     => "Ім'я",
        'phone'    => 'Телефон',
        'email'    => 'E-mail',
        'comment'  => 'Коментар',
        'product'  => 'Товар',
        'sku'      => 'Артикул',
        'page_url' => 'Сторінка',
        'referrer' => 'Referrer',
    ];
}

/**
 * Повний цикл: валідація → KeyCRM → дублі (email, Telegram).
 *
 * @param array $data сирі поля форми
 * @return array{ok:bool, duplicate:bool, error:string, http_code:int, crm_id:string,
 *               lead:array, crm:array, mail:array, telegram:array}
 */
function catcode_kfc_process(array $data)
{
    $lead = catcode_kfc_build_lead($data);

    $validation = catcode_kfc_validate($lead);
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
    if (catcode_kfc_is_duplicate($lead)) {
        catcode_kfc_log('Duplicate submission skipped, hash ' . catcode_kfc_lead_hash($lead));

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

    $crm = catcode_kfc_send_to_crm($lead);

    // Дублі йдуть незалежно від відповіді CRM — заявка не має губитися.
    $mail = catcode_kfc_notify_email($lead);
    $telegram = catcode_kfc_notify_telegram($lead);

    if (!$crm['ok']) {
        // Заявка не доїхала — лок знімаємо, інакше повторна спроба клієнта
        // у межах вікна вважалася б дублем і губилася б назавжди.
        catcode_kfc_release_duplicate($lead);
    }

    if ($crm['ok']) {
        catcode_kfc_log(sprintf(
            'OK %s created%s',
            KEYCRM_MODE,
            $crm['crm_id'] !== '' ? ', id=' . $crm['crm_id'] : ''
        ));
    } else {
        catcode_kfc_log_crm_error($crm);
    }

    if ($mail['sent'] === false && $mail['skipped'] === false) {
        catcode_kfc_log('Email notify FAILED: ' . $mail['error']);
    }
    if ($telegram['sent'] === false && $telegram['skipped'] === false) {
        catcode_kfc_log('Telegram notify FAILED: ' . $telegram['error']);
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

/**
 * Нормалізує сирі поля форми у структуру заявки.
 *
 * Розпізнає: name, phone, email, comment, type (тип заявки / яку кнопку натиснув
 * клієнт), product, product_sku, product_price, page_url, referrer, utm_*.
 * Усі інші непорожні поля потрапляють у 'extra' і йдуть у коментар.
 */
function catcode_kfc_build_lead(array $data)
{
    $known = [
        'name', 'phone', 'email', 'comment', 'type', 'product', 'product_sku',
        'product_price', 'page_url', 'referrer', 'website',
    ];

    $lead = [
        'name'          => catcode_kfc_field($data, 'name'),
        'phone'         => catcode_kfc_field($data, 'phone'),
        'email'         => catcode_kfc_field($data, 'email'),
        'comment'       => catcode_kfc_field($data, 'comment'),
        'type'          => catcode_kfc_field($data, 'type'),
        'product'       => catcode_kfc_field($data, 'product'),
        'product_sku'   => catcode_kfc_field($data, 'product_sku'),
        'product_price' => (float) catcode_kfc_field($data, 'product_price'),
        'page_url'      => catcode_kfc_field($data, 'page_url'),
        'referrer'      => catcode_kfc_field($data, 'referrer'),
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

    $lead['comment_text'] = catcode_kfc_manager_comment($lead);

    return $lead;
}

function catcode_kfc_validate(array $lead)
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

/**
 * Коментар менеджеру: тип заявки, коментар клієнта, товар, сторінка, інші поля.
 */
function catcode_kfc_manager_comment(array $lead)
{
    $labels = $GLOBALS['catcode_kfc_labels'];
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

/**
 * Пари «підпис → значення» для листа і Telegram.
 */
function catcode_kfc_lead_fields(array $lead)
{
    $labels = $GLOBALS['catcode_kfc_labels'];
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

/**
 * Створює заявку в KeyCRM.
 *
 * @return array{ok:bool, http_code:int, crm_id:string, error:string, payload:array, body:string}
 */
function catcode_kfc_send_to_crm(array $lead)
{
    $apiKey = trim(KEYCRM_API_KEY);

    if ($apiKey === '' || $apiKey === 'PUT_YOUR_KEYCRM_API_KEY_HERE') {
        catcode_kfc_log('CONFIG ERROR: KEYCRM_API_KEY не заданий');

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
            catcode_kfc_log('CONFIG ERROR: KEYCRM_MODE=card, але KEYCRM_PIPELINE_ID не задано');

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

    list($httpCode, $body, $curlError) = catcode_kfc_api_post($endpoint, $payload);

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

/**
 * Email-дубль заявки.
 *
 * @return array{sent:bool, skipped:bool, to:array, error:string}
 */
function catcode_kfc_notify_email(array $lead)
{
    $recipients = catcode_kfc_split_list(KEYCRM_NOTIFY_EMAILS);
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
    foreach (catcode_kfc_lead_fields($lead) as $label => $value) {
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

    // Відправку робить хост: standalone-relay — mail(), WordPress — wp_mail().
    if (!isset($GLOBALS['catcode_kfc_mail_callback']) || !is_callable($GLOBALS['catcode_kfc_mail_callback'])) {
        return ['sent' => false, 'skipped' => true, 'to' => $recipients, 'error' => ''];
    }

    $result = call_user_func($GLOBALS['catcode_kfc_mail_callback'], $recipients, $subject, $body, $headers);

    return [
        'sent'    => !empty($result['sent']),
        'skipped' => false,
        'to'      => $recipients,
        'error'   => isset($result['error']) ? (string) $result['error'] : '',
    ];
}

/**
 * Telegram-дубль заявки.
 *
 * @return array{sent:bool, skipped:bool, error:string}
 */
function catcode_kfc_notify_telegram(array $lead)
{
    $token = trim(KEYCRM_TG_TOKEN);
    $chats = catcode_kfc_split_list(KEYCRM_TG_CHATS);

    if ($token === '' || empty($chats)) {
        return ['sent' => false, 'skipped' => true, 'error' => ''];
    }

    $lines = [];
    $title = $lead['type'] !== '' ? $lead['type'] : 'Нова заявка з сайту';
    $lines[] = '<b>' . catcode_kfc_esc($title) . '</b>';

    foreach (catcode_kfc_lead_fields($lead) as $label => $value) {
        if ($label === $GLOBALS['catcode_kfc_labels']['type']) {
            continue; // вже в заголовку
        }
        $lines[] = '<b>' . catcode_kfc_esc($label) . ':</b> ' . catcode_kfc_esc($value);
    }

    return catcode_kfc_telegram_broadcast(implode("\n", $lines), $token, $chats);
}

/**
 * @param string       $text  HTML-повідомлення
 * @param string|null  $token
 * @param array|null   $chats
 * @return array{sent:bool, skipped:bool, error:string}
 */

/**
 * @param string       $text  HTML-повідомлення
 * @param string|null  $token
 * @param array|null   $chats
 * @return array{sent:bool, skipped:bool, error:string}
 */
function catcode_kfc_telegram_broadcast($text, $token = null, $chats = null)
{
    $token = $token === null ? trim(KEYCRM_TG_TOKEN) : $token;
    $chats = $chats === null ? catcode_kfc_split_list(KEYCRM_TG_CHATS) : $chats;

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

        list($code, $body, $curlError) = catcode_kfc_http_post_json(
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

/**
 * Відбиток заявки — за ним ловимо повторний сабміт того самого вмісту.
 */
function catcode_kfc_lead_hash(array $lead)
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
 * Хост-CMS може підставити власне сховище через $GLOBALS['catcode_kfc_dedupe_callback']
 * (WP робить це атомарним INSERT IGNORE у wp_options).
 */

/**
 * Чи це повтор заявки у вікні KEYCRM_DEDUPE_WINDOW.
 *
 * Сховище локів дає хост через catcode_kfc_dedupe_callback: standalone-relay — файли
 * в системному temp, WordPress — атомарний INSERT IGNORE у wp_options.
 */
function catcode_kfc_is_duplicate(array $lead)
{
    $window = (int) KEYCRM_DEDUPE_WINDOW;

    if ($window <= 0) {
        return false;
    }

    if (!isset($GLOBALS['catcode_kfc_dedupe_callback']) || !is_callable($GLOBALS['catcode_kfc_dedupe_callback'])) {
        return false;
    }

    return (bool) call_user_func($GLOBALS['catcode_kfc_dedupe_callback'], catcode_kfc_lead_hash($lead), $window);
}

/**
 * Знімає лок дубля — заявка не пройшла, тож повтор має бути дозволений.
 */
function catcode_kfc_release_duplicate(array $lead)
{
    if (isset($GLOBALS['catcode_kfc_dedupe_release_callback']) && is_callable($GLOBALS['catcode_kfc_dedupe_release_callback'])) {
        call_user_func($GLOBALS['catcode_kfc_dedupe_release_callback'], catcode_kfc_lead_hash($lead));
    }
}

function catcode_kfc_field(array $data, $key)
{
    $value = $data[$key] ?? '';

    if (is_array($value)) {
        $value = implode(', ', array_filter($value, 'is_scalar'));
    }

    return is_scalar($value) ? trim((string) $value) : '';
}

function catcode_kfc_split_list($raw)
{
    $parts = preg_split('/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);

    return array_values(array_map('trim', (array) $parts));
}

function catcode_kfc_esc($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function catcode_kfc_api_post($endpoint, array $payload)
{
    return catcode_kfc_http_post_json(KEYCRM_API_BASE . $endpoint, $payload, [
        'Authorization: Bearer ' . KEYCRM_API_KEY,
    ]);
}

/**
 * @return array{0:int, 1:string, 2:string} [httpCode, body, curlError]
 */

/**
 * POST JSON. Транспорт задає хост: standalone-relay ставить cURL,
 * WordPress — wp_remote_post. Без транспорту ядро нічого не шле.
 *
 * @return array{0:int, 1:string, 2:string} [httpCode, body, error]
 */
function catcode_kfc_http_post_json($url, array $payload, array $extraHeaders = [])
{
    $headers = array_merge([
        'Content-Type: application/json',
        'Accept: application/json',
    ], $extraHeaders);

    if (isset($GLOBALS['catcode_kfc_http_callback']) && is_callable($GLOBALS['catcode_kfc_http_callback'])) {
        return call_user_func($GLOBALS['catcode_kfc_http_callback'], $url, $payload, $headers);
    }

    return [0, '', 'HTTP transport is not configured'];
}

/**
 * Людські повідомлення для типових помилок конфігурації.
 */
function catcode_kfc_log_crm_error(array $crm)
{
    if ($crm['http_code'] === 401) {
        catcode_kfc_log('CONFIG ERROR: невірний KEYCRM_API_KEY (HTTP 401)');

        return;
    }

    if (stripos($crm['error'], 'Pipeline is not exist') !== false) {
        catcode_kfc_log('CONFIG ERROR: воронка не існує — створіть воронку в KeyCRM і впишіть її ID у '
            . 'KEYCRM_PIPELINE_ID, або перемкніть KEYCRM_MODE на \'order\' (HTTP ' . $crm['http_code'] . ')');

        return;
    }

    catcode_kfc_log('API ERROR HTTP ' . $crm['http_code'] . ': ' . substr($crm['body'], 0, 500));
}

/**
 * Лог подій. Куди саме писати — вирішує хост через catcode_kfc_log_callback.
 */
function catcode_kfc_log($message)
{
    if (isset($GLOBALS['catcode_kfc_log_callback']) && is_callable($GLOBALS['catcode_kfc_log_callback'])) {
        call_user_func($GLOBALS['catcode_kfc_log_callback'], (string) $message);
    }
}
