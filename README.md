# KeyCRM Form Catcher

Легкий universal form-catcher для статичних лендінгів: шле заявки з будь-якої HTML-форми у [KeyCRM](https://keycrm.app). Без CMS, без залежностей, без jQuery.

**2 файли:** `keycrm-catcher.php` (серверний relay, ховає API-ключ) + `keycrm-forms.js` (біндиться до форм).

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

`name`, `phone`, `email`, `comment`, `product`, а також будь-які `utm_*`. Телефон **або** email — обов'язковий. `page_url`, `referrer` і UTM-мітки JS додає сам: у режимі `order` стандартні UTM (`utm_source/medium/campaign/term/content`) передаються окремим об'єктом `marketing` (видно в аналітиці KeyCRM), решта — у коментар менеджеру.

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
- **Origin-перевірка**: впишіть свої домени в `KEYCRM_ALLOWED_ORIGINS` — і relay відхилятиме запити з чужих сайтів (плюс коректні CORS-заголовки тільки для ваших доменів).
- **Валідація**: телефон або email обов'язковий, email перевіряється на формат.
- **Лог**: вкажіть шлях у `KEYCRM_LOG_FILE` — писатимуться успіхи й помилки (зручно дебажити конфіг).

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
    phone: '+380671234567',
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
