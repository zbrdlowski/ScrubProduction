const { chromium } = require('playwright');
const assert = require('node:assert/strict');
(async () => {
  const browser = await chromium.launch({channel: 'chrome', headless: true});
  const page = await browser.newPage({viewport: {width: 1440, height: 1100}});
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  let posts = [], nextId = 1, failSave = false, failRead = false;
  let month = '';
  const calls = [];
  await page.route('**/scripts/social_calendar/api.php*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.method() === 'GET') {
      month = url.searchParams.get('month');
      if (failRead) { failRead = false; return route.fulfill({status: 500, json: {ok: false, error: 'Test read failure.'}}); }
      return route.fulfill({json: {ok: true, posts: posts.filter(post => post.publish_date.startsWith(month))}});
    }
    assert.equal(request.headers()['x-csrf-token'], 'social-calendar-ui-token');
    const data = request.postDataJSON();
    calls.push({action: url.searchParams.get('action'), data});
    if (failSave) { failSave = false; return route.fulfill({status: 409, json: {ok: false, error: 'Another user changed this post. Refresh the calendar.'}}); }
    if (url.searchParams.get('action') === 'delete') {
      const current = posts.find(post => post.id === data.id);
      assert.equal(data.version, current.version);
      posts = posts.filter(post => post.id !== data.id);
    } else if (data.id) {
      const current = posts.find(post => post.id === data.id);
      assert.equal(data.version, current.version);
      Object.assign(current, data, {version: current.version + 1});
    } else {
      posts.push({...data, id: nextId++, version: 1, created_by: 701, updated_by: 701, updated_at: '2026-12-09 12:00:00'});
    }
    return route.fulfill({json: {ok: true}});
  });
  const idle = () => page.waitForFunction(() => document.querySelector('.sc-calendar').getAttribute('aria-busy') === 'false' && !document.getElementById('sc-refresh').disabled);
  const save = async () => { await page.locator('#sc-save').click(); await page.waitForFunction(() => !document.getElementById('sc-dialog').open); await idle(); };
  try {
    await page.goto(process.env.SOCIAL_CALENDAR_TEST_URL || 'http://127.0.0.1:8097/.cache/social-calendar/preview.html');
    await idle();
    const currentMonth = month;
    assert.match(await page.locator('#sc-count').innerText(), /No posts yet/);
    assert.equal(await page.locator('.sc-is-today').count(), 1);
    await page.locator('[data-add-date="' + month + '-15"]').click();
    assert.equal(await page.locator('#sc-date').inputValue(), month + '-15');
    await page.locator('#sc-title-input').fill('Winter collection reveal');
    await page.locator('#sc-time').fill('14:30');
    await page.locator('#sc-status').selectOption('created');
    await page.locator('#sc-caption').fill('Meet the new collection.\n#scrubdesignz');
    await page.locator('#sc-notes').fill('Final cut approved.');
    await page.locator('#sc-asset').fill('https://example.com/final-video');
    await save();
    assert.equal(await page.locator('.sc-event').count(), 1);
    assert.match(await page.locator('.sc-event').innerText(), /14:30 · Instagram/);
    assert.match(await page.locator('.sc-event').getAttribute('class'), /sc-status-created/);
    assert.equal(await page.locator('#sc-total').innerText(), '1');
    await page.locator('[data-post-id="1"]').click();
    assert.equal(await page.locator('#sc-caption').inputValue(), 'Meet the new collection.\n#scrubdesignz');
    assert.equal(await page.locator('#sc-asset').inputValue(), 'https://example.com/final-video');
    await page.locator('#sc-status').selectOption('scheduled');
    await save();
    assert.equal(await page.locator('#sc-scheduled').innerText(), '1');
    assert.match(await page.locator('[data-date="' + month + '-15"]').getAttribute('class'), /sc-status-scheduled/);
    await page.locator('[data-add-date="' + month + '-15"]').click();
    await page.locator('#sc-title-input').fill('<img src=x onerror=alert(1)>');
    await page.locator('#sc-platform').selectOption('tiktok');
    await page.locator('#sc-status').selectOption('in_progress');
    await save();
    assert.equal(await page.locator('.sc-event').count(), 2);
    assert.equal(await page.locator('.sc-event img').count(), 0, 'Titles are rendered as text.');
    assert.match(await page.locator('[data-date="' + month + '-15"]').getAttribute('class'), /sc-status-in_progress/, 'Day reflects the least advanced post.');
    await page.locator('#sc-platform-filter').selectOption('instagram');
    assert.equal(await page.locator('.sc-event').count(), 1);
    assert.match(await page.locator('[data-date="' + month + '-15"]').getAttribute('class'), /sc-status-scheduled/);
    await page.locator('#sc-status-filter').selectOption('published');
    assert.match(await page.locator('#sc-count').innerText(), /No posts match/);
    await page.locator('#sc-platform-filter').selectOption('');
    await page.locator('#sc-status-filter').selectOption('');
    await page.locator('[data-post-id="1"]').click();
    await page.locator('#sc-title-input').fill('Do not lose this edit');
    failSave = true;
    await page.locator('#sc-save').click();
    await page.waitForFunction(() => !document.getElementById('sc-form-error').hidden);
    assert.match(await page.locator('#sc-form-error').innerText(), /Another user changed/);
    assert.equal(await page.locator('#sc-title-input').inputValue(), 'Do not lose this edit');
    assert.equal(await page.locator('#sc-dialog').isVisible(), true);
    page.once('dialog', dialog => dialog.accept());
    await page.locator('#sc-cancel').click();
    await page.locator('[data-post-id="2"]').click();
    await page.locator('#sc-delete').click();
    await page.locator('#sc-delete-no').click();
    assert.equal(posts.length, 2);
    await page.locator('#sc-delete').click();
    await page.locator('#sc-delete-yes').click();
    await page.waitForFunction(() => !document.getElementById('sc-dialog').open);
    await idle();
    assert.equal(await page.locator('.sc-event').count(), 1);
    await page.locator('#sc-next').click(); await idle();
    assert.notEqual(month, currentMonth);
    assert.equal(await page.locator('.sc-event').count(), 0);
    await page.locator('#sc-prev').click(); await idle();
    assert.equal(month, currentMonth);
    assert.equal(await page.locator('.sc-event').count(), 1);
    failRead = true;
    await page.locator('#sc-refresh').click(); await idle();
    assert.match(await page.locator('#sc-message').innerText(), /Test read failure/);
    assert.equal(await page.locator('.sc-event').count(), 0, 'Failed reads do not show stale data.');
    await page.locator('#sc-refresh').click(); await idle();
    assert.equal(await page.locator('.sc-event').count(), 1);
    // Populate all workflow colors for the visual check.
    ['idea', 'in_progress', 'created', 'uploaded', 'published'].forEach((status, index) => {
      posts.push({...posts[0], id: nextId++, title: ['Campaign brainstorm', 'Behind the scenes', 'Product details carousel', 'Meet the team', 'Weekend inspiration'][index], status,
        publish_date: month + '-' + String(5 + index * 3).padStart(2, '0'), platform: index % 2 ? 'facebook' : 'instagram', content_type: index === 2 ? 'carousel' : 'reel'});
    });
    await page.locator('#sc-refresh').click(); await idle();
    await page.screenshot({path: '.cache/social-calendar/calendar-desktop.png', fullPage: true});
    await page.locator('[data-post-id="1"]').click();
    await page.screenshot({path: '.cache/social-calendar/post-modal.png', fullPage: true});
    await page.keyboard.press('Escape');
    assert.equal(await page.locator('#sc-dialog').isVisible(), false);
    await page.setViewportSize({width: 390, height: 844});
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'No page overflow on mobile.');
    await page.screenshot({path: '.cache/social-calendar/calendar-mobile.png', fullPage: true});
    await page.locator('#sc-new').click();
    assert.equal(await page.locator('#sc-dialog').isVisible(), true);
    assert(await page.evaluate(() => { const r = document.getElementById('sc-dialog').getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth; }), 'Modal fits mobile viewport.');
    await page.locator('#sc-title-input').fill('Mobile post');
    await page.locator('#sc-status').selectOption('uploaded');
    await save();
    assert(posts.some(post => post.title === 'Mobile post'));
    assert.deepEqual(errors, []);
    assert(calls.some(call => call.action === 'delete'));
    console.log('social_calendar_ui: create/edit/delete, date selection, status/day colors, filters, navigation, CSRF, conflict recovery, read recovery, XSS, desktop and mobile passed.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
