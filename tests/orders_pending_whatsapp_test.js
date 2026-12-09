const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright');

(async () => {
  const root = path.resolve(__dirname, '..');
  const shared = fs.readFileSync(path.join(root, 'scripts/shared/whatsapp.js'), 'utf8');
  const sandbox = {window: {}};
  vm.runInNewContext(shared, sandbox);
  const api = sandbox.window.DarkscrubWhatsApp;
  for (const [input, expected] of [
    ['+421 (905) 123-456', '421905123456'], ['00421 905 123456', '421905123456'],
    ['+39 06 12345678', '390612345678'], ['+1 (202) 555-0123', '12025550123'],
    ['+421.905.123.456', '421905123456'], ['+123456789012345', '123456789012345']
  ]) assert.equal(api.normalizePhone(input), expected, input);
  for (const input of ['', null, '0905123456', '421905123456', '+00421905123456',
    '+44 (0)20 1234 5678', '+421905123456 ext 12', '+421905123456/+421905654321',
    '+421123', '+1234567890123456', 'javascript:alert(1)', '+421905123456?text=wrong']) {
    assert.equal(api.normalizePhone(input), '', String(input));
    assert.equal(api.buildLink(input, 'hello'), '', String(input));
    assert.equal(api.buildAppLink(input, 'hello'), '', String(input));
  }
  const specialText = 'Dobrý deň 👋\nOrder #123 & paid? + = <script>text</script>';
  const parsed = new URL(api.buildLink('+421905123456', specialText));
  assert.equal(parsed.origin, 'https://wa.me');
  assert.equal(parsed.pathname, '/421905123456');
  assert.equal(parsed.searchParams.get('text'), specialText);
  assert.equal(api.buildLink('+421905123456', ''), 'https://wa.me/421905123456');
  assert.equal(api.buildLink('+421905123456', '\ud800'), '');
  const native = new URL(api.buildAppLink('00421 (905) 123-456', specialText));
  assert.equal(native.protocol, 'whatsapp:');
  assert.equal(native.hostname, 'send');
  assert.equal(native.searchParams.get('phone'), '421905123456');
  assert.equal(native.searchParams.get('text'), specialText);
  assert.equal(api.buildAppLink('+421905123456', ''), 'whatsapp://send?phone=421905123456');
  assert.equal(api.buildAppLink('+421905123456', '\ud800'), '');

  const modalHtml = execFileSync(process.env.PHP_BINARY || 'php', ['-r',
    'require $argv[1]; $pendingContactsReady = true; require $argv[2];',
    path.join(root, 'includes/orders_pending_contact_helpers.php'),
    path.join(root, 'includes/orders_pending_contact_modal.php')], {encoding: 'utf8'});
  const browser = await chromium.launch({channel: 'chrome', headless: true});
  try {
    const page = await browser.newPage({viewport: {width: 1100, height: 1000}});
    const errors = [], writes = [], external = [];
    page.on('pageerror', e => errors.push(e.message));
    const fixture = id => ({
      ok: true, order_id: id, order_label: id === 4 ? '<img src=x onerror=alert(1)>' : 'TEST-' + id,
      status: id === 3 ? 'NEW' : 'PENDING', can_write: id !== 3 && id !== 5,
      csrf: 'fixture-csrf', request_token: 'a'.repeat(32), base_contact_id: 0,
      suggested_date: '2026-12-11', today: '2026-12-09',
      customer_email: 'test@example.invalid', customer_phone: id === 2 ? '' : '+421 (905) 123-456',
      customer_name: id === 4 ? '<img src=x onerror=alert(1)>' : id === 6 ? null : id === 2 ? 'Renée O\'Connor' : 'Ján Novák',
      scrub_user_name: id === 4 ? '<b>Employee</b>' : id === 6 ? '' : 'Mária Kováčová',
      history: [], has_more: id === 1, next_cursor: 1
    });
    const html = '<!doctype html><html><head><meta charset="utf-8">' +
      '<link rel="stylesheet" href="/dist/css/adminlte.min.css">' +
      '<link rel="stylesheet" href="/plugins/fontawesome-free/css/all.min.css">' +
      '<style>body{padding:24px;background:#20252a}</style></head><body>' +
      [1, 2, 3, 4, 5, 6].map(id => '<button class="js-pending-contact" data-order-id="' + id + '">Order ' + id + '</button>').join('') +
      modalHtml + '<script src="/plugins/jquery/jquery.min.js"></script>' +
      '<script src="/plugins/bootstrap/js/bootstrap.bundle.min.js"></script></body></html>';
    const files = {
      '/scripts/shared/whatsapp.js': 'scripts/shared/whatsapp.js',
      '/scripts/orders/pending_contacts.js': 'scripts/orders/pending_contacts.js',
      '/plugins/jquery/jquery.min.js': 'plugins/jquery/jquery.min.js',
      '/plugins/bootstrap/js/bootstrap.bundle.min.js': 'plugins/bootstrap/js/bootstrap.bundle.min.js',
      '/plugins/fontawesome-free/css/all.min.css': 'plugins/fontawesome-free/css/all.min.css',
      '/plugins/fontawesome-free/webfonts/fa-brands-400.woff2': 'plugins/fontawesome-free/webfonts/fa-brands-400.woff2',
      '/dist/css/adminlte.min.css': 'dist/css/adminlte.min.css'
    };
    await page.route('**/*', async route => {
      const request = route.request();
      const url = new URL(request.url());
      if (url.origin !== 'http://darkscrub.test') {
        external.push(request.url());
        return route.abort();
      }
      if (url.pathname === '/fixture') return route.fulfill({contentType: 'text/html', body: html});
      if (url.pathname === '/scripts/orders/pending_contacts.php') {
        if (request.method() === 'POST') {
          writes.push(new URLSearchParams(request.postData()));
          // Keep the modal open to inspect failure recovery without reloading the fixture.
          return route.fulfill({status: 409, json: {ok: false, error: 'Fixture save response'}});
        }
        const data = fixture(Number(url.searchParams.get('order_id')));
        if (url.searchParams.get('before_id') !== '0') {
          data.has_more = false;
          data.history = [{channel_label: 'Phone', contacted_label: '08.12.2026', actor_name: 'Test',
            outcome_label: 'No answer', next_label: '11.12.2026', note: 'Previous contact'}];
        }
        return route.fulfill({json: data});
      }
      if (files[url.pathname]) return route.fulfill({path: path.join(root, files[url.pathname]),
        contentType: url.pathname.endsWith('.css') ? 'text/css' : url.pathname.endsWith('.woff2') ? 'font/woff2' : 'text/javascript'});
      return route.abort();
    });
    await page.goto('http://darkscrub.test/fixture');
    const modal = page.locator('#pendingContactModal');
    const phone = modal.locator('.whatsapp-phone');
    const message = modal.locator('.whatsapp-message');
    const open = modal.locator('.whatsapp-open');
    const browserOpen = modal.locator('.whatsapp-browser');
    const channel = page.locator('#pendingContactChannel');
    const outcome = page.locator('#pendingContactOutcome');
    async function show(id) {
      await page.locator('.js-pending-contact[data-order-id="' + id + '"]').click();
      await modal.waitFor({state: 'visible'});
      await modal.locator('.pending-contact-loading').waitFor({state: 'hidden'});
      await page.waitForFunction(() => getComputedStyle(document.querySelector('#pendingContactModal .modal-dialog')).transform === 'none');
    }
    async function close() {
      await modal.locator('.modal-header [data-dismiss="modal"]').click();
      await modal.waitFor({state: 'hidden'});
    }
    await show(1);
    assert.equal(await phone.inputValue(), '+421 (905) 123-456');
    const expectedMessage = [
      'Hello Ján Novák,',
      'Thank you for your order.',
      'I can see that you successfully placed your order, but unfortunately, the final step, payment, has not been completed.',
      'We would kindly like to ask if there was a particular reason for this, or if you encountered any technical issues during the payment process that we should be aware of.',
      'Your feedback would be greatly appreciated.',
      'Thank you!',
      'Mária Kováčová',
      'SCRUB Designz'
    ].join('\n');
    assert.equal(await message.inputValue(), expectedMessage, 'Exact requested template with customer and signed-in user names');
    assert.equal(await open.getAttribute('target'), '_self');
    assert.equal(await open.getAttribute('rel'), 'noopener noreferrer');
    assert.equal(await browserOpen.getAttribute('target'), '_blank');
    assert.equal(await browserOpen.getAttribute('rel'), 'noopener noreferrer');
    const appLink = new URL(await open.getAttribute('href'));
    assert.equal(appLink.protocol, 'whatsapp:');
    assert.equal(appLink.searchParams.get('phone'), '421905123456');
    assert.equal(appLink.searchParams.get('text'), expectedMessage, 'Names and newlines survive the app link');
    assert.equal(new URL(await browserOpen.getAttribute('href')).searchParams.get('text'), expectedMessage);
    assert.equal(new URL(await browserOpen.getAttribute('href')).origin, 'https://wa.me');
    assert.equal(await open.getAttribute('aria-disabled'), 'false');
    await message.fill(specialText);
    assert.equal(new URL(await open.getAttribute('href')).searchParams.get('text'), specialText);
    assert.equal(new URL(await browserOpen.getAttribute('href')).searchParams.get('text'), specialText);
    await modal.locator('.pending-contact-more').click();
    await modal.locator('.pending-contact-history-entry').waitFor();
    assert.equal(await message.inputValue(), specialText, 'History paging retains the current draft');

    // Exercise the real click handler, cancelling navigation so no customer data leaves the test.
    await open.evaluate(el => {
      el.addEventListener('click', event => event.preventDefault(), {once: true});
      el.click();
    });
    assert.equal(await channel.inputValue(), 'whatsapp');
    assert.equal(await outcome.inputValue(), '', 'Opening a chat does not claim delivery');
    assert.equal(await page.locator('#pendingContactNote').inputValue(), '');
    assert.equal(writes.length, 0, 'Opening a chat must not record a contact');
    await channel.selectOption('phone');
    await browserOpen.evaluate(el => {
      el.addEventListener('click', event => event.preventDefault(), {once: true});
      el.click();
    });
    assert.equal(await channel.inputValue(), 'whatsapp');
    assert.equal(writes.length, 0, 'Browser fallback must not record a contact');
    await outcome.selectOption('message_sent');
    await page.locator('#pendingContactNote').fill('Sent after checking WhatsApp');
    await modal.locator('.pending-contact-save').click();
    await modal.locator('.pending-contact-error').waitFor({state: 'visible'});
    assert.equal(writes.length, 1);
    assert.equal(writes[0].get('channel'), 'whatsapp');
    assert.equal(writes[0].get('outcome'), 'message_sent');
    assert.equal(writes[0].get('note'), 'Sent after checking WhatsApp');
    assert.equal(writes[0].get('phone'), null, 'Draft recipient must not alter stored customer data');
    assert.equal(await open.getAttribute('aria-disabled'), 'false', 'Composer recovers after a failed save');
    await outcome.selectOption('cancel_requested');
    assert.equal(await page.locator('#pendingContactNext').isDisabled(), true);
    await outcome.selectOption('message_sent');
    assert.equal(await page.locator('#pendingContactNext').isDisabled(), false);
    const output = path.join(root, '.cache', 'pending-whatsapp');
    fs.mkdirSync(output, {recursive: true});
    await close();
    await show(1);
    assert.equal(await modal.locator('.modal-body').evaluate(el => el.scrollTop), 0);
    await page.screenshot({path: path.join(output, 'desktop.png')});
    await close();
    await show(2);
    assert.equal(await phone.inputValue(), '');
    assert.equal(await message.inputValue(), expectedMessage.replace('Ján Novák', "Renée O'Connor"), 'Changing orders refreshes the customer name');
    assert.equal(await open.getAttribute('href'), null);
    assert.equal(await browserOpen.getAttribute('href'), null);
    assert.equal(await channel.inputValue(), '', 'New order must not inherit a contact method');
    await phone.fill('0905123456');
    assert.equal(await open.getAttribute('href'), null, 'Local number requires an explicit country code');
    assert.equal(await browserOpen.getAttribute('href'), null);
    await phone.fill('0039 06 12345678');
    assert.equal(new URL(await open.getAttribute('href')).searchParams.get('phone'), '390612345678');
    assert.equal(new URL(await browserOpen.getAttribute('href')).pathname, '/390612345678');
    await close();
    for (const id of [3, 5]) {
      await show(id);
      assert.equal(await modal.locator('.pending-contact-whatsapp').isVisible(), false);
      assert.equal(await modal.locator('.pending-contact-save').isVisible(), false);
      assert.equal(await open.getAttribute('href'), null);
      assert.equal(await browserOpen.getAttribute('href'), null);
      await close();
    }
    await show(4);
    assert.equal(await modal.locator('img').count(), 0, 'Order label must be plain text');
    assert.match(await message.inputValue(), /<img src=x onerror=alert\(1\)>/);
    assert.match(await message.inputValue(), /<b>Employee<\/b>/);
    assert.equal(await modal.locator('.pending-contact-whatsapp b').count(), 0, 'Names are plain text, never HTML');
    await close();
    await show(6);
    const unnamedMessage = await message.inputValue();
    assert.ok(unnamedMessage.startsWith('Hello,\n'));
    assert.ok(unnamedMessage.endsWith('Thank you!\nSCRUB Designz'));
    assert.doesNotMatch(unnamedMessage, /undefined|null|#NAME#|#SCRUB_USER#/);
    await close();
    await page.setViewportSize({width: 390, height: 844});
    await show(1);
    const dimensions = await modal.locator('.modal-content').evaluate(el => ({width: el.scrollWidth, client: el.clientWidth}));
    assert.ok(dimensions.width <= dimensions.client + 1, 'Modal fits a mobile viewport');
    await page.screenshot({path: path.join(output, 'mobile.png')});
    assert.deepEqual(errors, []);
    assert.deepEqual(external, [], 'No external service is contacted during tests');
    console.log('WhatsApp: native app and browser links, phone and URL validation; Pending composer, history, explicit save, order switching, permissions and mobile layout passed.');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
