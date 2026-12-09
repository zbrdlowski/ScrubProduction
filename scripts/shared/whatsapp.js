(function (root) {
  'use strict';

  if (root.DarkscrubWhatsApp) return;
  var sequence = 0;

  // Require an explicit international prefix; guessing from a local number can
  // address a different customer. Preserve significant zeros (e.g. Italian numbers).
  function normalizePhone(value) {
    var phone = String(value == null ? '' : value).trim();
    if (!/^[+\d\s().-]+$/.test(phone) || /\(\s*0\s*\)/.test(phone)) return '';
    phone = phone.replace(/[\s().-]/g, '');
    var match = /^(?:\+|00)([1-9]\d{6,14})$/.exec(phone);
    return match ? match[1] : '';
  }

  function buildMessageLink(phone, message, nativeApp) {
    var number = normalizePhone(phone);
    if (!number) return '';
    var text = String(message == null ? '' : message);
    try {
      var base = nativeApp ? 'whatsapp://send?phone=' + number : 'https://wa.me/' + number;
      return base + (text ? (nativeApp ? '&' : '?') + 'text=' + encodeURIComponent(text) : '');
    } catch (error) {
      return '';
    }
  }

  function buildLink(phone, message) {
    return buildMessageLink(phone, message, false);
  }

  function buildAppLink(phone, message) {
    return buildMessageLink(phone, message, true);
  }

  // Reusable, independent of jQuery and the Orders page. Customer data is always
  // assigned as text/value, never HTML. This opens a draft; it does not send it.
  function mount(container, options) {
    options = options || {};
    var document = container.ownerDocument;
    var prefix = 'darkscrub-whatsapp-' + (++sequence);
    var disabled = false;
    function element(tag, className, text) {
      var node = document.createElement(tag);
      if (className) node.className = className;
      if (text) node.textContent = text;
      return node;
    }

    var box = element('section', 'whatsapp-composer border border-secondary rounded p-3');
    box.setAttribute('aria-labelledby', prefix + '-title');
    var title = element('h6', 'mb-3', 'WhatsApp message');
    title.id = prefix + '-title';
    box.appendChild(title);

    var phoneGroup = element('div', 'form-group');
    var phoneLabel = element('label', '', 'Recipient phone');
    phoneLabel.htmlFor = prefix + '-phone';
    var phone = element('input', 'form-control form-control-sm whatsapp-phone');
    phone.id = prefix + '-phone';
    phone.type = 'tel';
    phone.autocomplete = 'off';
    phone.maxLength = 80;
    phone.placeholder = '+421 905 123 456';
    phone.setAttribute('aria-describedby', prefix + '-phone-help');
    var phoneHelp = element('small', 'form-text', 'Include the country code (+ or 00). Changes here apply to this message only.');
    phoneHelp.id = prefix + '-phone-help';
    phoneGroup.appendChild(phoneLabel);
    phoneGroup.appendChild(phone);
    phoneGroup.appendChild(phoneHelp);
    box.appendChild(phoneGroup);

    var messageGroup = element('div', 'form-group');
    var messageLabel = element('label', '', 'Message');
    messageLabel.htmlFor = prefix + '-message';
    var message = element('textarea', 'form-control form-control-sm whatsapp-message');
    message.id = prefix + '-message';
    message.rows = 3;
    message.maxLength = 2000;
    messageGroup.appendChild(messageLabel);
    messageGroup.appendChild(message);
    box.appendChild(messageGroup);

    var validation = element('div', 'small text-warning mb-2 whatsapp-validation');
    validation.id = prefix + '-validation';
    validation.setAttribute('aria-live', 'polite');
    phone.setAttribute('aria-describedby', phoneHelp.id + ' ' + validation.id);
    box.appendChild(validation);

    var link = element('a', 'btn btn-success btn-sm whatsapp-open');
    // Let the browser hand the URI to the installed app without opening a blank tab.
    link.target = '_self';
    link.rel = 'noopener noreferrer';
    var icon = element('i', 'fab fa-whatsapp mr-1');
    icon.setAttribute('aria-hidden', 'true');
    link.appendChild(icon);
    link.appendChild(document.createTextNode('Open WhatsApp App'));
    box.appendChild(link);
    var browserLink = element('a', 'btn btn-link btn-sm text-light whatsapp-browser', 'Open in browser');
    browserLink.target = '_blank';
    browserLink.rel = 'noopener noreferrer';
    box.appendChild(browserLink);
    box.appendChild(element('p', 'small mt-2 mb-0',
      'Review and send in WhatsApp using the account signed in on this device.'));

    function updateLink(anchor, url) {
      var available = !disabled && !!url;
      if (available) anchor.href = url;
      else anchor.removeAttribute('href');
      anchor.classList.toggle('disabled', !available);
      anchor.setAttribute('aria-disabled', available ? 'false' : 'true');
      anchor.tabIndex = available ? 0 : -1;
    }

    function update() {
      var url = buildAppLink(phone.value, message.value);
      var validPhone = !!normalizePhone(phone.value);
      updateLink(link, url);
      updateLink(browserLink, buildLink(phone.value, message.value));
      phone.setAttribute('aria-invalid', validPhone || !phone.value ? 'false' : 'true');
      validation.textContent = validPhone
        ? (url ? '' : 'Please check the message text.')
        : (phone.value ? 'Enter a full international number, starting with + or 00, without an extension.'
          : 'Enter the customer\'s phone number to open WhatsApp.');
    }

    phone.addEventListener('input', update);
    message.addEventListener('input', update);
    [link, browserLink].forEach(function (anchor) {
      anchor.addEventListener('click', function (event) {
        update();
        if (disabled || !anchor.hasAttribute('href')) {
          event.preventDefault();
          return;
        }
        if (typeof options.onOpen === 'function') options.onOpen();
      });
    });
    container.appendChild(box);
    update();

    return {
      setContact: function (contact) {
        contact = contact || {};
        phone.value = String(contact.phone == null ? '' : contact.phone);
        message.value = String(contact.message == null ? '' : contact.message);
        update();
      },
      setDisabled: function (value) {
        disabled = !!value;
        phone.disabled = disabled;
        message.disabled = disabled;
        update();
      },
      reset: function () {
        phone.value = '';
        message.value = '';
        update();
      }
    };
  }

  root.DarkscrubWhatsApp = {normalizePhone: normalizePhone, buildLink: buildLink, buildAppLink: buildAppLink, mount: mount};
})(window);
