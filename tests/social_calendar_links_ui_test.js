const {chromium} = require('playwright');
const assert = require('node:assert/strict');
(async () => {
  const browser = await chromium.launch({channel: 'chrome', headless: true});
  const page = await browser.newPage({viewport: {width: 1600, height: 1100}});
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  const target = 'https://www.instagram.com/p/DgShrriCPPN/?img_index=1';
  const cover = 'https://media.example.test/cover.png';
  let posts, tasks, saved;
  await page.context().route('https://www.instagram.com/**', route => route.fulfill({contentType: 'text/html', body: '<title>Published post</title>'}));
  await page.route('https://media.example.test/**', route => route.request().url().includes('missing')
    ? route.fulfill({status: 404, body: ''})
    : route.fulfill({contentType: 'image/png', body: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', 'base64')}));
  await page.route('**/scripts/social_calendar/api.php*', route => {
    const req = route.request();
    if (req.method() === 'POST') {
      saved = req.postDataJSON();
      assert.equal(req.headers()['x-csrf-token'], 'social-calendar-ui-token');
      Object.assign(posts.find(p => p.id === saved.id), saved);
      return route.fulfill({json: {ok: true}});
    }
    const month = new URL(req.url()).searchParams.get('month');
    if (!posts) {
      const base = {title: 'GIVEAWAY PROMO', publish_date: month + '-09', publish_time: '10:00', status: 'published', platform: 'instagram', content_type: 'reel', caption: '', notes: '', asset_url: '', published_url: target, thumbnail_url: '', version: 1};
      posts = [
        {...base, id: 1},
        {...base, id: 2, title: 'Reel with cover', publish_date: month + '-10', thumbnail_url: cover},
        {...base, id: 3, title: 'Missing image', publish_date: month + '-11', thumbnail_url: 'https://media.example.test/missing.png'},
        {...base, id: 4, title: 'Unsafe link', publish_date: month + '-12', published_url: 'javascript:alert(1)'},
        {...base, id: 5, title: 'Asset image', publish_date: month + '-13', asset_url: cover},
      ];
      tasks = [{...base, id: 6, publish_date: null, thumbnail_url: cover}];
    }
    return route.fulfill({json: {ok: true, posts, tasks}});
  });
  const idle = () => page.waitForFunction(() => document.querySelector('.sc-calendar').getAttribute('aria-busy') === 'false');
  try {
    await page.goto('http://127.0.0.1:8097/.cache/social-calendar/preview.html'); await idle();
    const link = page.locator('[data-post-id="1"] .sc-published-link');
    assert.equal(await link.getAttribute('target'), '_blank');
    assert.match(await link.getAttribute('rel'), /noopener/);
    assert.equal(await link.getAttribute('href'), target);
    await page.waitForFunction(() => document.querySelector('[data-post-id="1"] .sc-platform-icon').naturalWidth > 0);
    assert.equal(await link.locator('.sc-platform-icon').isVisible(), true);
    assert.equal(await link.locator('.sc-platform-fallback').isVisible(), false);
    const popupPromise = page.waitForEvent('popup');
    await link.click();
    const popup = await popupPromise; await popup.waitForLoadState();
    assert.equal(popup.url(), target);
    assert.equal(await page.locator('#sc-dialog').isVisible(), false, 'Opening the post must not open the editor.');
    await popup.close();
    const image = page.locator('[data-post-id="2"] .sc-post-thumbnail');
    await image.scrollIntoViewIfNeeded();
    await page.waitForFunction(() => document.querySelector('[data-post-id="2"] .sc-post-thumbnail').naturalWidth > 0);
    assert.equal(await image.getAttribute('src'), cover);
    assert.equal(await page.locator('[data-post-id="4"] a').count(), 0, 'Unsafe stored URL is not rendered.');
    await page.locator('[data-post-id="3"]').scrollIntoViewIfNeeded();
    await page.waitForFunction(() => !document.querySelector('[data-post-id="3"] .sc-post-thumbnail'));
    assert.equal(await page.locator('[data-post-id="3"] .sc-published-link').count(), 1, 'Image failure leaves a working link.');
    assert.equal(await page.locator('[data-post-id="5"] .sc-post-thumbnail').getAttribute('src'), cover);
    await page.locator('.sc-task summary').click();
    assert.equal(await page.locator('.sc-task .sc-published-link').count(), 1);
    await page.locator('[data-post-id="2"] .sc-event-edit').click();
    assert.equal(await page.locator('#sc-thumbnail').inputValue(), cover);
    await page.locator('#sc-thumbnail').fill('https://media.example.test/replacement.png');
    await page.locator('#sc-save').click();
    await page.waitForFunction(() => !document.getElementById('sc-dialog').open); await idle();
    assert.equal(saved.thumbnail_url, 'https://media.example.test/replacement.png');
    assert.equal(await page.locator('[data-post-id="2"] .sc-post-thumbnail').getAttribute('src'), saved.thumbnail_url);
    await page.screenshot({path: '.cache/social-calendar/post-links.png', fullPage: true});
    await page.setViewportSize({width: 390, height: 844});
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    assert.deepEqual(errors, []);
    posts[0].platform = 'x';
    await page.route('**/images/icons/instagram.png', route => route.fulfill({status: 404, body: ''}));
    await page.reload(); await idle();
    await page.waitForFunction(() => !document.querySelector('[data-post-id="2"] .sc-platform-icon'));
    assert.equal(await page.locator('[data-post-id="1"] .sc-platform-fallback').isVisible(), true, 'Unknown platform uses an arrow.');
    assert.equal(await page.locator('[data-post-id="2"] .sc-platform-fallback').isVisible(), true, 'Missing icon uses an arrow.');
    console.log('social_calendar_links_ui: new-tab navigation, independent edit action, thumbnails, image fallback, unsafe URL rejection, task links, thumbnail edits and mobile passed.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
