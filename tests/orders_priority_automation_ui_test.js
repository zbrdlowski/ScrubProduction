const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');

(async () => {
  const root = path.resolve(__dirname, '..');
  const source = fs.readFileSync(path.join(root, 'includes/orders.php'), 'utf8');
  const helper = path.join(root, 'includes/orders_priority_automation.php');
  const indicator = execFileSync(process.env.PHP_BINARY || 'php', ['-r',
    'require $argv[1]; echo ordersPriorityAiIndicator(true);', helper], {encoding: 'utf8'});
  const empty = execFileSync(process.env.PHP_BINARY || 'php', ['-r',
    'require $argv[1]; echo ordersPriorityAiIndicator(false);', helper], {encoding: 'utf8'});
  assert.equal(empty, '');
  const css = ['orders-status-cell', 'orders-status-layout', 'orders-status-content', 'orders-ai-priority-warning'].map(name => {
    const match = source.match(new RegExp(`\\.${name}\\s*\\{[^}]+\\}`));
    assert.ok(match, `Missing production CSS: ${name}`);
    return match[0];
  }).join('\n');
  const browser = await chromium.launch({channel: 'chrome', headless: true});
  try {
    const page = await browser.newPage({viewport: {width: 760, height: 300}});
    await page.route('**/*', route => route.abort());
    await page.setContent(`<!doctype html><html><head><style>
      body {background:#20252a;color:#fff;font:14px Arial;margin:24px}
      table {border-collapse:collapse;width:100%} th,td {border:1px solid #48515a;padding:12px;text-align:center}
      .badge {padding:5px 10px;border-radius:4px;background:#d69e1b;color:#171b20}
      .status {background:#32738c;color:#fff}.caption {color:#b0b9c1;margin-bottom:12px}
      ${css}</style></head><body><p class="caption">Orders · priority indicator test</p>
      <table><thead><tr><th>Order</th><th>Priority</th><th>Status</th><th>Assigned</th></tr></thead>
      <tbody><tr><td>Fixture A</td><td><span class="badge">Deadline · 08.12.2026</span></td><td class="orders-status-cell"><div class="orders-status-layout">${indicator}<div class="orders-status-content"><span class="badge status">In Progress</span></div></div></td><td>—</td></tr>
      <tr><td>Fixture B</td><td><span class="badge">Manual Deadline</span></td><td class="orders-status-cell"><div class="orders-status-layout">${empty}<div class="orders-status-content"><span class="badge status">In Progress</span></div></div></td><td>—</td></tr></tbody></table></body></html>`);
    const badge = page.locator('.orders-ai-priority-warning');
    assert.equal(await badge.count(), 1);
    assert.equal(await badge.innerText(), '!');
    assert.equal(await badge.getAttribute('title'), 'Pushed by Ai');
    assert.equal(await badge.getAttribute('aria-label'), 'Pushed by Ai');
    await badge.focus();
    assert.equal(await badge.evaluate(el => document.activeElement === el), true);
    const style = await badge.evaluate(el => {
      const css = getComputedStyle(el);
      return {color: css.color, background: css.backgroundColor, radius: css.borderRadius};
    });
    assert.equal(style.background, 'rgb(255, 193, 7)');
    assert.equal(style.color, 'rgb(33, 37, 41)');
    assert.equal(style.radius, '50%');
    assert.equal(await page.locator('tbody tr').nth(1).locator('.orders-ai-priority-warning').count(), 0);
    const output = path.join(root, '.cache', 'orders-priority-automation');
    fs.mkdirSync(output, {recursive: true});
    await page.screenshot({path: path.join(output, 'indicator.png')});
    console.log('orders_priority_automation_ui: indicator in Status, tooltip, keyboard focus and manual row without indicator passed');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
