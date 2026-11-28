(function () {
  var ENDPOINT = '/send.php';
  var SUCCESS_TEXT = 'Спасибо! Заявка принята, скоро свяжемся с вами';
  var NETWORK_ERROR_TEXT = 'Не удалось отправить заявку. Проверьте интернет и попробуйте ещё раз.';

  function isLeadForm(form) {
    return form.matches('form') && form.querySelector('[name="phone"], [type="tel"]');
  }

  function getStatusElement(form) {
    var status = form.querySelector('.lead-form__status');
    if (status) return status;
    status = document.createElement('div');
    status.className = 'lead-form__status';
    status.setAttribute('role', 'status');
    status.style.cssText = 'margin-top:12px;font-size:15px;line-height:1.4;';
    form.appendChild(status);
    return status;
  }

  function showStatus(form, text, isError) {
    var status = getStatusElement(form);
    status.textContent = text;
    status.style.color = isError ? '#c0392b' : '#2e7d32';
  }

  function setBusy(button, busy) {
    if (!button) return;
    if (busy) {
      button.dataset.originalText = button.textContent;
      button.textContent = 'Отправляем...';
    } else if (button.dataset.originalText) {
      button.textContent = button.dataset.originalText;
    }
    button.disabled = busy;
  }

  async function sendForm(form) {
    var button = form.querySelector('[type="submit"], button:not([type])');
    var data = new FormData(form);
    if (!data.has('source')) data.append('source', form.id || form.getAttribute('name') || location.pathname);

    setBusy(button, true);
    showStatus(form, '', false);

    try {
      var response = await fetch(form.getAttribute('action') || ENDPOINT, { method: 'POST', body: data });
      var result = await response.json();
      if (!response.ok || !result.ok) {
        showStatus(form, result.message || NETWORK_ERROR_TEXT, true);
        return;
      }
      form.reset();
      showStatus(form, result.message || SUCCESS_TEXT, false);
    } catch (error) {
      showStatus(form, NETWORK_ERROR_TEXT, true);
    } finally {
      setBusy(button, false);
    }
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!isLeadForm(form)) return;
    event.preventDefault();
    sendForm(form);
  });
})();