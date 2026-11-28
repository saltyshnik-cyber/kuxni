(function () {
  'use strict';

  var TEXT = {
    sending: 'Отправляем...',
    success: 'Спасибо! Заявка принята, скоро свяжемся с вами',
    again: 'Отправить ещё одну',
    name: 'Укажите имя — хотя бы 2 символа.',
    phone: 'Проверьте номер: нужно 10–15 цифр.',
    badReply: 'Сервер ответил неожиданно. Позвоните нам: +7 (918) 089-22-54.',
    network: 'Нет связи с сервером. Проверьте интернет и попробуйте ещё раз.'
  };

  var CSS = [
    'form.is-sent>*:not(.lead-success){display:none!important}',
    '.lead-success{display:grid;gap:10px;justify-items:start;padding:26px 22px;border-radius:22px;background:#fff;border:1.5px solid #CF9A62;color:#101210}',
    '.lead-success__icon{width:52px;height:52px;border-radius:50%;display:grid;place-items:center;background:linear-gradient(135deg,#EDC593,#CF9A62);color:#1B1209}',
    '.lead-success b{font-size:20px;line-height:1.3}',
    '.lead-success p{font-size:14.5px;color:#5C574E}',
    'button[aria-busy="true"]{opacity:.7;cursor:wait}'
  ].join('');

  function injectStyles() {
    var style = document.createElement('style');
    style.textContent = CSS;
    document.head.appendChild(style);
  }

  function countDigits(value) {
    return value.replace(/\D+/g, '').length;
  }

  function findNote(form) {
    var note = form.querySelector('.form-note');
    if (note) { return note; }
    note = document.createElement('p');
    note.className = 'form-note';
    note.setAttribute('role', 'status');
    note.setAttribute('aria-live', 'polite');
    form.appendChild(note);
    return note;
  }

  function setNote(form, text, kind) {
    var note = findNote(form);
    note.textContent = text;
    note.className = 'form-note' + (kind ? ' ' + kind : '');
  }

  function validate(form) {
    var name = form.elements.name;
    var phone = form.elements.phone;
    if (!name || name.value.trim().length < 2) {
      return { field: name, message: TEXT.name };
    }
    var digits = countDigits(phone.value);
    if (digits < 10 || digits > 15) {
      return { field: phone, message: TEXT.phone };
    }
    return null;
  }

  function buildData(form) {
    var data = new FormData(form);
    if (!data.get('csrf')) {
      var meta = document.querySelector('meta[name="csrf-token"]');
      if (meta) { data.set('csrf', meta.getAttribute('content') || ''); }
    }
    return data;
  }

  function setBusy(form, busy) {
    var button = form.querySelector('button[type="submit"]');
    form.dataset.busy = busy ? '1' : '';
    if (!button) { return; }
    if (busy) {
      button.dataset.label = button.textContent;
      button.textContent = TEXT.sending;
    } else if (button.dataset.label) {
      button.textContent = button.dataset.label;
    }
    button.disabled = busy;
    button.setAttribute('aria-busy', busy ? 'true' : 'false');
  }

  function showSuccess(form, message) {
    form.reset();
    setNote(form, '', '');

    var box = document.createElement('div');
    box.className = 'lead-success';
    box.setAttribute('role', 'status');

    var icon = document.createElement('span');
    icon.className = 'lead-success__icon';
    icon.innerHTML = '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5 10 17.5 19 7.5"/></svg>';

    var title = document.createElement('b');
    title.textContent = message || TEXT.success;

    var again = document.createElement('button');
    again.type = 'button';
    again.className = 'btn btn-line';
    again.textContent = TEXT.again;
    again.addEventListener('click', function () {
      box.remove();
      form.classList.remove('is-sent');
    });

    box.appendChild(icon);
    box.appendChild(title);
    box.appendChild(again);
    form.appendChild(box);
    form.classList.add('is-sent');
  }

  function readReply(response) {
    return response.text().then(function (raw) {
      try {
        return JSON.parse(raw);
      } catch (error) {
        return null;
      }
    });
  }

  function send(form) {
    setBusy(form, true);
    setNote(form, '', '');

    fetch(form.getAttribute('action') || 'api/submit.php', {
      method: 'POST',
      body: buildData(form),
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
      credentials: 'same-origin'
    })
      .then(readReply)
      .then(function (reply) {
        if (!reply) {
          setNote(form, TEXT.badReply, 'err');
        } else if (reply.ok) {
          showSuccess(form, TEXT.success);
        } else {
          setNote(form, reply.message || TEXT.badReply, 'err');
        }
      })
      .catch(function () {
        setNote(form, TEXT.network, 'err');
      })
      .then(function () {
        setBusy(form, false);
      });
  }

  function onSubmit(event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.elements.phone) { return; }

    // Перехватываем раньше любых старых обработчиков, чтобы заявка не ушла дважды.
    event.preventDefault();
    event.stopImmediatePropagation();
    if (form.dataset.busy === '1') { return; }

    var problem = validate(form);
    if (problem) {
      setNote(form, problem.message, 'err');
      if (problem.field) { problem.field.focus(); }
      return;
    }
    send(form);
  }

  injectStyles();
  document.addEventListener('submit', onSubmit, true);
})();
