const {chromium} = require('playwright');
const assert = require('node:assert/strict');
(async () => {
  const browser = await chromium.launch({channel: 'chrome', headless: true});
  const page = await browser.newPage({viewport: {width: 1600, height: 1100}});
  let records = [], nextId = 1, failDrop = false, month = '';
  const errors = [], calls = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.route('**/scripts/social_calendar/api.php*', async route => {
    const req = route.request(), url = new URL(req.url());
    if (req.method() === 'GET') {
      month = url.searchParams.get('month');
      return route.fulfill({json: {ok: true, posts: records.filter(r => r.publish_date?.startsWith(month)), tasks: records.filter(r => !r.publish_date)}});
    }
    assert.equal(req.headers()['x-csrf-token'], 'social-calendar-ui-token');
    const data = req.postDataJSON(), action = url.searchParams.get('action');
    calls.push({action, data});
    if (['plan_task', 'move_post'].includes(action) && failDrop) {
      failDrop = false;
      return route.fulfill({status: 409, json: {ok: false, error: 'Another user changed this task. Refresh the calendar.'}});
    }
    let record = records.find(r => r.id === data.id);
    if (data.id) assert.equal(data.version, record.version);
    if (action === 'plan_task') {
      assert.equal(record.publish_date, null);
      record.publish_date = data.publish_date; record.version++;
    } else if (action === 'move_post') {
      assert(record.publish_date);
      record.publish_date = data.publish_date; record.version++;
    } else if (action === 'delete') {
      records = records.filter(r => r.id !== data.id);
    } else {
      const values = {...data, publish_date: action === 'save_task' ? null : data.publish_date};
      if (record) Object.assign(record, values, {version: record.version + 1});
      else { record = {...values, id: nextId++, version: 1, updated_at: '2026-12-09 12:00:00'}; records.push(record); }
    }
    return route.fulfill({json: {ok: true, id: record?.id}});
  });
  const idle = () => page.waitForFunction(() => document.querySelector('.sc-calendar').getAttribute('aria-busy') === 'false' && !document.getElementById('sc-refresh').disabled);
  const save = async () => { await page.locator('#sc-save').click(); await page.waitForFunction(() => !document.getElementById('sc-dialog').open); await idle(); };
  const add = async (title, status = 'idea') => {
    await page.locator('#sc-new-task').click();
    assert.equal(await page.locator('#sc-date').isVisible(), false);
    await page.locator('#sc-title-input').fill(title);
    await page.locator('#sc-status').selectOption(status);
    await page.locator('#sc-notes').fill('Film a short behind-the-scenes clip.');
    await page.locator('#sc-caption').fill('Our next big idea!');
    await page.locator('#sc-asset').fill('https://example.com/brief');
    await save();
  };
  try {
    await page.goto('http://127.0.0.1:8097/.cache/social-calendar/preview.html'); await idle();
    const ratio = await page.evaluate(() => {
      const a = document.querySelector('.sc-workspace>.sc-panel').getBoundingClientRect().width;
      const b = document.querySelector('.sc-task-panel').getBoundingClientRect().width;
      return a / (a + b);
    });
    assert(Math.abs(ratio - .85) < .001, 'Desktop columns are 85:15.');
    await add('Behind the scenes');
    assert.equal(await page.locator('.sc-task').count(), 1);
    assert.equal(await page.locator('.sc-event').count(), 0);
    await page.locator('.sc-task summary').click();
    assert.equal(await page.locator('.sc-task[open]').count(), 1);
    assert.match(await page.locator('.sc-task-body').innerText(), /Film a short/);
    await page.locator('[data-task-action=edit]').click();
    await page.locator('#sc-status').selectOption('created');
    await page.locator('#sc-title-input').fill('Behind the scenes — ready');
    await save();
    assert.match(await page.locator('.sc-task-status').innerText(), /Created/);
    await page.reload(); await idle();
    assert.match(await page.locator('.sc-task').innerText(), /ready/);
    const date = month + '-15';
    await page.locator('.sc-task summary').dragTo(page.locator('[data-date="' + date + '"]'));
    await page.waitForFunction(() => document.getElementById('sc-dialog').open);
    await idle();
    assert.equal(await page.locator('#sc-date').inputValue(), date);
    assert.equal(await page.locator('#sc-status').inputValue(), 'created');
    assert.equal(await page.locator('#sc-caption').inputValue(), 'Our next big idea!');
    assert.equal(await page.locator('#sc-asset').inputValue(), 'https://example.com/brief');
    assert.equal(await page.locator('.sc-task').count(), 0);
    assert.equal(await page.locator('.sc-event').count(), 1);
    assert.equal(records.length, 1, 'Drop moves the existing record.');
    await page.locator('#sc-time').fill('16:30');
    await save();
    assert.match(await page.locator('.sc-event').innerText(), /16:30/);
    await page.locator('.sc-event').dragTo(page.locator('[data-date="' + month + '-17"]'));
    await page.waitForFunction(() => document.querySelector('[data-date$="-17"] .sc-event'));
    await idle();
    assert.equal(records[0].publish_date, month + '-17');
    assert.equal(records[0].publish_time, '16:30');
    assert.equal(await page.locator('#sc-dialog').isVisible(), false);
    const moveCount = calls.length;
    await page.locator('.sc-event').dragTo(page.locator('[data-date="' + month + '-17"]'));
    assert.equal(calls.length, moveCount, 'Dropping on the same day is a no-op.');
    failDrop = true;
    await page.locator('.sc-event').dragTo(page.locator('[data-date="' + month + '-19"]'));
    await page.waitForFunction(() => document.getElementById('sc-message').textContent.includes('Another user'));
    assert.equal(records[0].publish_date, month + '-17');
    await page.locator('.sc-event').dragTo(page.locator('.sc-task-panel'));
    await page.waitForFunction(() => document.querySelectorAll('.sc-task').length === 1);
    await idle();
    assert.equal(await page.locator('.sc-event').count(), 0);
    assert.equal(records.length, 1);
    assert.equal(records[0].publish_date, null);
    assert.equal(records[0].publish_time, '16:30');
    assert.equal(records[0].status, 'created');
    await page.locator('.sc-task summary').dragTo(page.locator('[data-date="' + date + '"]'));
    await page.waitForFunction(() => document.getElementById('sc-dialog').open);
    assert.equal(await page.locator('#sc-time').inputValue(), '16:30');
    await page.locator('#sc-cancel').click();
    await add('Product launch', 'in_progress');
    failDrop = true;
    await page.locator('.sc-task summary').dragTo(page.locator('[data-date="' + month + '-18"]'));
    await page.waitForFunction(() => document.getElementById('sc-message').textContent.includes('Another user'));
    assert.equal(await page.locator('.sc-task').count(), 1, 'Failed drop preserves sidebar task.');
    assert.equal(await page.locator('.sc-event').count(), 1);
    assert.equal(await page.locator('#sc-dialog').isVisible(), false);
    await add('Community Q&A');
    await add('<img src=x onerror=alert(1)>', 'uploaded');
    assert.equal(await page.locator('#sc-tasks img').count(), 0);
    await page.locator('.sc-task summary').first().click();
    await page.screenshot({path: '.cache/social-calendar/tasks-desktop.png', fullPage: true});
    await page.setViewportSize({width: 390, height: 844});
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    const task = page.locator('.sc-task').first();
    if (!(await task.getAttribute('open') === '')) await task.locator('summary').click();
    await task.locator('[data-task-action=plan]').click();
    assert.equal(await page.locator('#sc-date').isVisible(), true);
    await page.locator('#sc-date').fill(month + '-22');
    await save();
    assert.equal(await page.locator('.sc-task').count(), 2);
    assert.equal(await page.locator('.sc-event').count(), 2);
    const remaining = page.locator('.sc-task').first();
    await remaining.locator('summary').click();
    await remaining.locator('[data-task-action=edit]').click();
    await page.locator('#sc-delete').click();
    await page.locator('#sc-delete-yes').click();
    await page.waitForFunction(() => !document.getElementById('sc-dialog').open); await idle();
    assert.equal(await page.locator('.sc-task').count(), 1);
    await page.locator('.sc-event').first().click();
    await page.locator('#sc-title-input').fill('Returned with edits');
    await page.locator('#sc-return-task').click();
    await page.waitForFunction(() => !document.getElementById('sc-dialog').open); await idle();
    assert.equal(await page.locator('.sc-task').count(), 2);
    assert(records.some(r => r.title === 'Returned with edits' && r.publish_date === null));
    await page.screenshot({path: '.cache/social-calendar/tasks-mobile.png', fullPage: true});
    assert(calls.some(call => call.action === 'plan_task'));
    assert.deepEqual(errors, []);
    console.log('social_calendar_tasks_ui: task CRUD, day-to-day moves, same-day no-op, return to empty sidebar, replan, conflict recovery, data preservation and mobile return with edits passed.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
