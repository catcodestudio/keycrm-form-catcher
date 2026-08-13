# KeyCRM Form Catcher

Легкий universal form-catcher для статичних лендінгів: шле заявки з будь-якої HTML-форми у [KeyCRM](https://keycrm.app). Без CMS, без залежностей, без jQuery.

**2 файли:** `keycrm-catcher.php` (серверний relay, ховає API-ключ) + `keycrm-forms.js` (біндиться до форм).

Для WordPress є готовий плагін з інтеграцією Contact Form 7 — `wordpress/keycrm-form-catcher/` (див. розділ «WordPress + Contact Form 7» нижче).

Автор: **CatCode** — https://catcode.com.ua

---

## Установка

1. Закиньте `keycrm-catcher.php` і `keycrm-forms.js` у корінь сайту (або куди зручно).
2. У `keycrm-catcher.php` вгорі впишіть свій API-ключ (KeyCRM → Налаштування → API):

```php
const KEYCRM_API_KEY = 'ваш_ключ';
```

3. Підключіть JS і додайте формі атрибут `data-keycrm`:

```html
<form data-keycrm data-success="Дякуємо! Ми зв'яжемось з вами.">
  <input type="text" name="name" placeholder="Ім'я">
  <input type="tel" name="phone" placeholder="Телефон">
  <input type="email" name="email" placeholder="Email">
  <textarea name="comment"></textarea>
  <!-- honeypot проти ботів (сховайте через CSS) -->
  <input type="text" name="website" style="position:absolute;left:-9999px" tabindex="-1" autocomplete="off">
  <button type="submit">Відправити</button>
</form>
<script src="/keycrm-forms.js"></script>
```

Готово. Робочий приклад — `example.html`.

### Атрибути форми

| Атрибут | Що робить |
|---|---|
| `data-keycrm` | увімкнути перехоплення форми (обов'язково) |
| `data-endpoint="/api/keycrm-catcher.php"` | шлях до relay (дефолт `/keycrm-catcher.php`) |
| `data-success="Текст"` | повідомлення після успішної відправки |
| `data-redirect="/thank-you.html"` | редірект після успіху (замість повідомлення) |

### Поля, які розуміє relay

`name`, `phone`, `email`, `comment`, `type` (тип заявки — яку саме кнопку натиснув клієнт), `product`, `product_sku`, `product_price`, а також будь-які `utm_*`. Невідомі непорожні поля йдуть у коментар менеджеру своїми ж підписами. Телефон **або** email — обов'язковий. `page_url`, `referrer` і UTM-мітки JS додає сам: у режимі `order` стандартні UTM (`utm_source/medium/campaign/term/content`) передаються окремим об'єктом `marketing` (видно в аналітиці KeyCRM), решта — у коментар менеджеру.

---

## Два режими

Перемикається константою `KEYCRM_MODE` у PHP-файлі:

### `order` (дефолт — працює одразу)

Створює **замовлення** через `POST /order`. Не потребує жодних налаштувань у CRM — джерело з `KEYCRM_SOURCE_NAME` (дефолт `Website Form`) створиться автоматично. Працює навіть у тріалі. Якщо у формі є поле `product`, воно піде у замовлення як товар.

### `card` (потребує воронку)

Створює **картку ліда** через `POST /pipelines/cards`. Потрібно:

1. Створити воронку в KeyCRM (Ліди → Воронки).
2. Вписати її ID у `KEYCRM_PIPELINE_ID` (видно в URL воронки).
3. Опційно — `KEYCRM_SOURCE_ID` (ID джерела з довідника).

Якщо воронки нема, KeyCRM поверне `403 Pipeline is not exist` — relay запише зрозумілу помилку конфігурації в лог і віддасть відвідувачу нейтральне повідомлення.

---

## Безпека

- **API-ключ ніколи не світиться у фронтенді** — він тільки в PHP на сервері.
- **Honeypot**: поле `website` — люди його не бачать, боти заповнюють. Непорожнє → тихий фейковий success (бот не дізнається, що його зловили).
- **Rate-limit**: максимум `KEYCRM_RATE_LIMIT` заявок з одного IP за годину (дефолт 10). Лічильники — файли в системному temp.
- **Захист від дубля**: повторна заявка з тим самим вмістом (дабл-клік, ретрай) у вікні `KEYCRM_DEDUPE_WINDOW` секунд (дефолт 300) не створює другу заявку в CRM і не шле другий лист. Клієнт при цьому бачить звичайний success. `0` — вимкнути.
- **Origin-перевірка**: впишіть свої домени в `KEYCRM_ALLOWED_ORIGINS` — і relay відхилятиме запити з чужих сайтів (плюс коректні CORS-заголовки тільки для ваших доменів).
- **Валідація**: телефон або email обов'язковий, email перевіряється на формат.
- **Лог**: вкажіть шлях у `KEYCRM_LOG_FILE` — писатимуться успіхи й помилки (зручно дебажити конфіг).

---

## Дубль заявки: email і Telegram

Крім CRM, relay може продублювати кожну заявку:

```php
const KEYCRM_NOTIFY_EMAILS = 'sales@company.com, boss@company.com';
const KEYCRM_MAIL_FROM     = 'Site <no-reply@company.com>';

const KEYCRM_TG_TOKEN = '123456:AA...';        // бот з @BotFather
const KEYCRM_TG_CHATS = '-1001234567890';      // кілька — через кому; тема форуму: -1001234567890:42
```

Порожнє значення = дубль вимкнено. Дублі йдуть незалежно від відповіді CRM — заявка не губиться, навіть якщо API недоступний.

---

## WordPress + Contact Form 7

`wordpress/keycrm-form-catcher/` — плагін, який використовує те саме ядро (`keycrm-catcher.php` у режимі бібліотеки), але дані бере з CF7:

- ролі полів визначаються за **типами тегів** CF7, тож працюють автоназви (`text-32`, `tel-635`, `email-278`);
- на сторінці товару в заявку автоматично додається **назва і артикул товару** (з поля `product-id`/`product-name` форми або з URL сторінки — через WooCommerce);
- у налаштуваннях: ключ, режим, вибір джерела зі списку KeyCRM, отримувачі email, Telegram і **тип заявки для кожної форми**;
- журнал заявок в адмінці: що пішло в CRM, на пошту і в Telegram;
- після кожної заявки викликається екшен `catcode_lead_captured` — його слухає [Telegram Order Notifications](https://catcode.com.ua/modules/keycrm-form-catcher/) і шле повідомлення своїм шаблоном.

Установка: закиньте папку `wordpress/keycrm-form-catcher` у `wp-content/plugins/`, активуйте, заповніть налаштування в «Налаштування → KeyCRM Form Catcher».

> Ядро в плагіні — це **копія** кореневого `keycrm-catcher.php` у `wordpress/keycrm-form-catcher/lib/`. Після правок ядра копію треба оновити (`cp keycrm-catcher.php wordpress/keycrm-form-catcher/lib/`), інакше WP-плагін лишиться на старій версії.

У WP захист від дубля тримається не на файлах, а на атомарному `INSERT IGNORE` у `wp_options` — два паралельні сабміти дають рівно одну заявку в CRM. Дубль видно в журналі рядком «⏭ дубль — у CRM не відправлено». Якщо інший плагін перериває відправку CF7 (антиспам, додаткова валідація), заявка в CRM не їде.

---

## Історія версій

- **1.2.0** — захист від подвійного сабміту (`KEYCRM_DEDUPE_WINDOW`, у WP — атомарний лок); CF7-адаптер поважає `$abort` інших плагінів; зрозуміла помилка, коли API-ключ не заданий; ім'я клієнта беремо з поля, яке справді схоже на ім'я; `uninstall.php` зносить таблицю, опції й локи.
- **1.1.0** — дубль заявки на email і в Telegram, тип заявки, артикул товару, плагін для WordPress + Contact Form 7.
- **1.0.0** — relay + JS-біндер для статичних лендінгів.

---

## Кастомні події

На формі спрацьовують `CustomEvent`-и — можна вішати аналітику чи власну логіку:

```js
const form = document.querySelector('form[data-keycrm]');

form.addEventListener('keycrm:success', (e) => {
  // e.detail — відповідь сервера, напр. {ok: true}
  gtag('event', 'generate_lead');
});

form.addEventListener('keycrm:error', (e) => {
  console.warn('KeyCRM error:', e.detail);
});
```

---

## Використання без keycrm-forms.js (CF7, кастомний JS, будь-що)

Relay приймає звичайний POST (form-encoded або JSON), тож слати можна звідки завгодно:

```js
fetch('/keycrm-catcher.php', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({
    name: 'Іван',
    phone: '+38 (050) 123-45-67',
    comment: 'Передзвоніть мені',
    page_url: location.href,
    utm_source: 'google',
  }),
})
  .then((r) => r.json())
  .then((res) => console.log(res)); // {ok: true}
```

Для Contact Form 7 — повісьте це на подію `wpcf7mailsent` і зберіть поля з `event.detail.inputs`.

---

## Вимоги

PHP 7.4+ з розширенням cURL. Ніяких composer-залежностей.


## 🔗 CatCode

Модуль розробляє і підтримує студія **[CatCode](https://catcode.com.ua)**.

- 📄 Сторінка модуля з документацією та ліцензією: **https://catcode.com.ua/modules/keycrm-form-catcher/**
- 🧩 Усі наші модулі для OpenCart та WooCommerce: https://catcode.com.ua/modules/
- ✉️ Підтримка: catcode.info@gmail.com
