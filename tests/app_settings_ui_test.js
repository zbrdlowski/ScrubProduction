const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const { spawn, execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

(async () => {
  const root = path.resolve(__dirname, '..');
  const temporary = fs.mkdtempSync(path.join(os.tmpdir(), 'darkscrub-settings-test-'));
  const sessions = JSON.parse(execFileSync('php', ['tests/app_settings_sessions.php', temporary], { cwd: root, encoding: 'utf8' }));
  const port = Number(process.env.APP_SETTINGS_TEST_PORT || 8110);
  const base = `http://127.0.0.1:${port}`;
  const server = spawn('php', ['-d', `session.save_path=${temporary}`, '-S', `127.0.0.1:${port}`, '-t', root], { cwd: root, windowsHide: true, stdio: 'ignore' });
  let browser;
  try {
    let ready = false;
    for (let attempt = 0; attempt < 50; attempt++) {
      if (server.exitCode !== null) throw new Error('Test server exited; choose an unused port.');
      try { await fetch(`${base}/login.php`); ready = true; break; } catch { await new Promise(resolve => setTimeout(resolve, 100)); }
    }
    assert.ok(ready, 'Test server started');
    const endpoint = `${base}/scripts/admin/app_settings.php`;
    assert.equal((await fetch(endpoint)).status, 405);
    assert.equal((await fetch(endpoint, {method: 'POST'})).status, 403);
    for (const role of ['worker', 'admin']) {
      const response = await fetch(endpoint, {method: 'POST', headers: {Cookie: `PHPSESSID=${sessions[role]}`}, body: new URLSearchParams({section: 'general', action: 'save', csrf: 'invalid'})});
      assert.equal(response.status, 403, `${role}: permission or CSRF gate`);
    }
    browser = await chromium.launch({channel: 'chrome', headless: true});
    const page = await browser.newPage({viewport: {width: 1440, height: 1100}});
    await page.context().addCookies([{name: 'PHPSESSID', value: sessions.admin, url: base}]);
    await page.goto(`${base}/index.php?page=app_settings`);
    assert.equal((await page.locator('.app-settings h2').innerText()).trim(), 'Application Settings');
    assert.match(await page.locator('.as-network').innerText(), /blocked/);
    await page.locator('#as-app_name').fill('');
    // Bypass browser required validation to exercise server-side validation, without saving anything.
    const validation = await page.evaluate(async () => {
      const data = new FormData(document.querySelector('.as-form'));
      const response = await fetch('scripts/admin/app_settings.php', {method: 'POST', body: data});
      return response.text();
    });
    assert.match(validation, /Application name must contain/);
    await page.screenshot({path: path.join(root, '.cache/app-settings/live-desktop.png'), fullPage: true});
    const worker = await browser.newContext();
    await worker.addCookies([{name: 'PHPSESSID', value: sessions.worker, url: base}]);
    const workerPage = await worker.newPage();
    await workerPage.goto(`${base}/index.php?page=app_settings`);
    assert.equal(await workerPage.locator('.as-form').count(), 0, 'Worker cannot view settings');
    await worker.close();

    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    let submitted;
    await page.route('**/scripts/admin/app_settings.php', async route => {
      submitted = new URLSearchParams(route.request().postData());
      await route.fulfill({contentType: 'text/html', body: '<p role="status">Settings saved.</p>'});
    });
    await page.route('**/index.php?page=app_settings&section=*', async route => {
      const section = new URL(route.request().url()).searchParams.get('section');
      await route.fulfill({contentType: 'text/html', body: fs.readFileSync(path.join(root, `.cache/app-settings/${section}.html`), 'utf8')});
    });
    for (const width of [1440, 390, 320]) {
      await page.setViewportSize({width, height: 1000});
      for (const section of ['general', 'fedex', 'base']) {
        await page.goto(`${base}/.cache/app-settings/${section}.html`);
        assert.equal(await page.locator('.as-form').count(), 1);
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${section}/${width}: no horizontal page overflow`);
        const fit = await page.locator('.as-field .form-control, .as-actions button, .as-tabs a').evaluateAll(elements => elements.every(element => {
          const box = element.getBoundingClientRect();
          return box.width > 0 && box.left >= 0 && box.right <= innerWidth + 1;
        }));
        assert.ok(fit, `${section}/${width}: controls within viewport`);
        assert.equal(await page.locator('input[type="password"]').evaluateAll(elements => elements.every(element => element.value === '')), true);
        await page.screenshot({path: path.join(root, `.cache/app-settings/${section}-${width}.png`), fullPage: true});
      }
    }
    await page.setViewportSize({width: 1440, height: 1100});
    await page.goto(`${base}/.cache/app-settings/fedex.html`);
    await page.locator('#as-FEDEX_CLIENT_ID').fill('replacement-ui-key');
    await page.getByRole('button', {name: 'Reset', exact: true}).click();
    assert.equal(await page.locator('#as-FEDEX_CLIENT_ID').inputValue(), '');
    await page.locator('#as-FEDEX_TRACKING_SYNC_LIMIT').fill('150');
    await page.getByRole('button', {name: 'Save settings'}).click();
    await page.getByRole('status').waitFor();
    assert.equal(submitted.get('csrf'), 'ui-test-csrf');
    assert.equal(submitted.get('values[FEDEX_TRACKING_SYNC_LIMIT]'), '150');
    assert.equal(submitted.get('values[FEDEX_CLIENT_SECRET]'), '');
    assert.equal(submitted.get('version'), '1');
    await page.goto(`${base}/.cache/app-settings/fedex.html`);
    await page.getByRole('link', {name: 'Base.com'}).click();
    assert.equal(await page.locator('#as-BASE_API_TOKEN').count(), 1, 'Section navigation');
    await page.getByRole('button', {name: 'Test connection'}).click();
    await page.getByRole('status').waitFor();
    assert.equal(submitted.get('action'), 'test');
    assert.equal(submitted.get('section'), 'base');
    assert.deepEqual(errors, []);
    console.log('Settings HTTP permission/CSRF checks and desktop/390px/320px UI tests passed.');
  } finally {
    if (browser) await browser.close();
    server.kill();
    await new Promise(resolve => server.exitCode !== null ? resolve() : server.once('exit', resolve));
    if (path.dirname(path.resolve(temporary)) !== path.resolve(os.tmpdir()) || !path.basename(temporary).startsWith('darkscrub-settings-test-')) {
      throw new Error('Refusing to remove an unexpected test directory.');
    }
    fs.rmSync(temporary, {recursive: true, force: true});
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
