/**
 * KeyCRM Form Catcher — front-end binder
 * Авто-бінд усіх <form data-keycrm> і відправка заявок у relay (keycrm-catcher.php).
 *
 * Атрибути форми:
 *   data-keycrm            — увімкнути перехоплення (обов'язково)
 *   data-endpoint="..."    — URL relay (дефолт '/keycrm-catcher.php')
 *   data-success="..."     — текст повідомлення про успіх
 *   data-redirect="..."    — URL редіректу після успіху (має пріоритет над data-success)
 *
 * Події на формі: keycrm:success, keycrm:error (detail = відповідь сервера)
 *
 * (c) CatCode — https://catcode.com.ua
 */
(function () {
  'use strict';

  const DEFAULT_ENDPOINT = '/keycrm-catcher.php';
  const SENDING_TEXT = 'Відправляємо…';
  const DEFAULT_SUCCESS = 'Дякуємо! Вашу заявку відправлено.';
  const DEFAULT_ERROR = 'Не вдалося відправити заявку. Спробуйте ще раз.';

  const getUtmParams = () => {
    const params = new URLSearchParams(window.location.search);
    const utm = {};
    for (const [key, value] of params.entries()) {
      if (key.indexOf('utm_') === 0 && value !== '') {
        utm[key] = value;
      }
    }
    return utm;
  };

  const showMessage = (form, text, isError) => {
    let box = form.querySelector('.keycrm-message');
    if (!box) {
      box = document.createElement('div');
      box.className = 'keycrm-message';
      form.appendChild(box);
    }
    box.textContent = text;
    box.style.marginTop = '10px';
    box.style.color = isError ? '#c0392b' : '#27ae60';
  };

  const setSending = (form, sending) => {
    const button = form.querySelector('[type="submit"]');
    if (!button) {
      return;
    }
    if (sending) {
      button.dataset.keycrmLabel = button.textContent;
      button.disabled = true;
      button.textContent = SENDING_TEXT;
    } else {
      button.disabled = false;
      if (button.dataset.keycrmLabel) {
        button.textContent = button.dataset.keycrmLabel;
      }
    }
  };

  const handleSubmit = (form, event) => {
    event.preventDefault();
    if (form.dataset.keycrmSending === '1') {
      return;
    }
    form.dataset.keycrmSending = '1';
    setSending(form, true);

    const payload = {};
    const formData = new FormData(form);
    for (const [key, value] of formData.entries()) {
      if (typeof value === 'string') {
        payload[key] = value;
      }
    }
    Object.assign(payload, getUtmParams());
    payload.page_url = window.location.href;
    payload.referrer = document.referrer || '';

    const endpoint = form.dataset.endpoint || DEFAULT_ENDPOINT;

    fetch(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    })
      .then((response) => response.json())
      .then((result) => {
        if (result && result.ok) {
          form.dispatchEvent(new CustomEvent('keycrm:success', { detail: result }));
          if (form.dataset.redirect) {
            window.location.href = form.dataset.redirect;
            return;
          }
          form.reset();
          showMessage(form, form.dataset.success || DEFAULT_SUCCESS, false);
        } else {
          form.dispatchEvent(new CustomEvent('keycrm:error', { detail: result }));
          showMessage(form, (result && result.error) || DEFAULT_ERROR, true);
        }
      })
      .catch((error) => {
        form.dispatchEvent(new CustomEvent('keycrm:error', { detail: { error: String(error) } }));
        showMessage(form, DEFAULT_ERROR, true);
      })
      .finally(() => {
        form.dataset.keycrmSending = '0';
        setSending(form, false);
      });
  };

  const init = () => {
    const forms = document.querySelectorAll('form[data-keycrm]');
    for (const form of forms) {
      form.addEventListener('submit', (event) => handleSubmit(form, event));
    }
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
