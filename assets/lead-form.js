(function () {
  var ENDPOINT = 'api/submit.php';
  var SUCCESS_TEXT = 'Спасибо! Заявка принята, скоро свяжемся с вами';
  var NETWORK_ERROR_TEXT = 'Не удалось отправить заявку. Проверьте интернет и попробуйте ещё раз.';

  function isLeadForm(form) {
    if (!form || !form.matches || !form.matches('form')) return false;
    return !!form.querySelector('[name="phone"], [type="tel"]');
  }

  function statusElement(form) {
    var status = form.querySelector('.form-note, .lead-form__status');
    if (status) return status;

    status = document.createElement('p');
    status.className = 'lead-form__status';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    status.style.cssText = 'margin-top:12px;font-size:15px;line-height:1.4;';
    form.appendChild(status);

    return status;
  }

  function showStatus(form, text, isError) {
    var status = statusElement(form);
    status.textContent = text;
    status.classList.remove('ok', 'err');
    if (text !== '') status.classList.add(isError ? 'err' : 'ok');
    // Подстраховка для разметки, где классы .ok/.err не описаны.
    status.style.color = text === '' ? '' : (isError ? '#B0432B' : '#2E7D4F');
  }

  function markInvalid(fieldName, invalid) {
    var form = document.querySelectorAll('form.js-lead');
    var selector = '[name="' + fieldName + '"]';
    for (var i = 0; i < form.length; i++) {
      var field = form[i].querySelector(selector);
      if (field) field.setAttribute('aria-invalid', invalid ? 'true' : 'false');
    }
  }

  function setBusy(button, busy) {
    if (!button) return;
    if (busy) {
      button.dataset.originalText = button.textContent;
      button.textContent = 'Отправляем...';
    } else if (button.dataset.originalText) {
      button.textContent = button.dataset.originalText;
      delete button.dataset.originalText;
    }
    button.disabled = busy;
  }

  function resolveEndpoint(form) {
    var action = form.getAttribute('action');
    if (!action || action === '#') return ENDPOINT;
    return action;
  }

  async function sendForm(form) {
    if (form.dataset.sending === '1') return;

    // Формы помечены novalidate, поэтому проверяем поля сами.
    if (typeof form.checkValidity === 'function' && !form.checkValidity()) {
      if (typeof form.reportValidity === 'function') form.reportValidity();
      return;
    }

    var button = form.querySelector('[type="submit"], button:not([type])');
    var data = new FormData(form);
    if (!data.has('source')) {
      data.append('source', form.id || form.getAttribute('name') || location.pathname);
    }

    form.dataset.sending = '1';
    setBusy(button, true);
    showStatus(form, '', false);

    try {
      var response = await fetch(resolveEndpoint(form), {
        method: 'POST',
        body: data,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin'
      });

      var raw = await response.text();
      var result = {};
      try {
        result = raw ? JSON.parse(raw) : {};
      } catch (parseError) {
        throw new Error('server');
      }

      if (!response.ok || !result.ok) {
        if (result.errors) {
          Object.keys(result.errors).forEach(function (key) {
            markInvalid(key, true);
          });
        }
        showStatus(form, result.message || NETWORK_ERROR_TEXT, true);
        return;
      }

      form.reset();
      showStatus(form, result.message || SUCCESS_TEXT, false);
    } catch (error) {
      showStatus(form, NETWORK_ERROR_TEXT, true);
    } finally {
      form.dataset.sending = '0';
      setBusy(button, false);
    }
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!isLeadForm(form)) return;

    event.preventDefault();
    sendForm(form);
  });

  // При вводе убираем подсветку ошибки у поля.
  document.addEventListener('input', function (event) {
    var field = event.target;
    if (field && field.getAttribute && field.getAttribute('aria-invalid') === 'true') {
      field.setAttribute('aria-invalid', 'false');
    }
  });
})();
