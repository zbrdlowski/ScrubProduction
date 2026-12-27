const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');

(async () => {
  const root = path.resolve(__dirname, '..');
  const cache = path.join(root, '.cache/custom-order-item-note');
  const fixtures = ['ui_assigned','ui_unassigned','ui_exported','ui_manager','ui_list'];
  for (const fixture of fixtures) execFileSync(process.env.CUSTOM_ORDERS_TEST_PHP || 'php',
    [path.join(__dirname, 'custom_order_item_note_test.php'), fixture], {cwd:root});
  const html = Object.fromEntries(fixtures.map(name => [name, fs.readFileSync(path.join(cache, name + '.html'), 'utf8')]));
  const browser = await chromium.launch({channel:'chrome',headless:true});
  try {
    const page = await browser.newPage({viewport:{width:1700,height:1100}});
    const errors = [];
    let state = 'ui_assigned', detailLoads = 0, savedItem = null;
    page.on('pageerror', error => errors.push(error.message));
    const detailHtml = () => html[state].split('<!-- CUSTOM_ORDER_DETAIL_START -->')[1].split('<!-- CUSTOM_ORDER_DETAIL_END -->')[0];
    await page.route('**/*', async route => {
      const request = route.request(), url = new URL(request.url());
      if (url.origin !== 'http://localhost' || !url.pathname.startsWith('/darkscrub/')) return route.abort();
      const relative = decodeURIComponent(url.pathname.slice('/darkscrub/'.length));
      if (relative === 'scripts/custom_orders/get_order_detail.php') {
        detailLoads++;
        return route.fulfill({json:{ok:true,order_id:123,html:detailHtml()}});
      }
      if (relative === 'scripts/custom_orders/take_order.php') {
        state = 'ui_assigned';
        return route.fulfill({json:{ok:true,assignment_html:'<span class="custom-order-assigned-avatar-wrap"><span class="custom-order-assigned-avatar">D</span><button type="button" class="custom-order-remove-assignment-btn" data-assignment-id="234" data-custom-order-id="123">&times;</button></span>'}});
      }
      if (relative === 'scripts/custom_orders/remove_order_assignment.php') {
        state = 'ui_unassigned';
        return route.fulfill({json:{
          ok:true,
          assignment_html:'<button type="button" class="custom-order-take-btn" data-custom-order-id="123">Take</button>',
          assignment_list_html:'<span class="text-muted">-</span>'
        }});
      }
      if (relative === 'scripts/custom_orders/save_item.php') {
        savedItem = request.postData();
        return route.fulfill({json:{ok:true}});
      }
      if (relative.endsWith('.php')) throw new Error('Unexpected endpoint: ' + relative);
      if (relative.startsWith('.cache/custom-order-item-note/') && relative.endsWith('.html')) {
        return route.fulfill({contentType:'text/html',body:relative.endsWith('/ui_list.html') ? html.ui_list : html[state]});
      }
      const file = path.resolve(root, relative);
      if (!file.startsWith(root + path.sep) || !fs.existsSync(file)) return route.fulfill({status:404,body:''});
      return route.fulfill({body:fs.readFileSync(file),contentType:({'.css':'text/css','.js':'text/javascript'})[path.extname(file)] || 'application/octet-stream'});
    });
    const load = async name => {
      state = name === 'ui_list' ? 'ui_unassigned' : name;
      await page.goto('http://localhost/darkscrub/.cache/custom-order-item-note/' + name + '.html');
    };
    const form = page.locator('#custom-item-inline-edit-456');
    const title = form.locator('[name="title"]');
    const noteFields = page.locator('[name="scrub_note"], [name="spec_graphics_my_item_note"], [name="spec_graphics_buyer_note"]');
    await load('ui_assigned');
    assert.equal(await noteFields.count(), 0);
    for (const name of ['title','sku','qty','unit_price','custom_label']) {
      assert.equal(await form.locator(`[name="${name}"]`).isEnabled(), true, name);
    }
    assert.equal(await form.getByRole('link', {name:'Edit graphics specifications'}).count(), 0);
    const subcategory = form.getByLabel('Graphics subcategory');
    const material = form.locator('[name="spec_graphics_material"]');
    const riderNumber = form.locator('[name="spec_graphics_number"]');
    const description = form.getByLabel('Production description');
    const categoryPicker = form.locator('[data-bike-category-picker]');
    const originalMaterial = await material.inputValue();
    assert.equal(await riderNumber.isVisible(), true);
    assert.equal(await categoryPicker.isVisible(), true);
    assert.equal(await description.isDisabled(), true);
    await subcategory.selectOption('UNIVERSAL');
    assert.equal(await riderNumber.isHidden(), true);
    assert.equal(await riderNumber.isDisabled(), true);
    assert.equal(await categoryPicker.isHidden(), true);
    assert.equal(await description.isEditable(), true);
    assert.equal(await material.inputValue(), originalMaterial);
    await description.fill('Print replacement decals');
    await subcategory.selectOption('PARTS_JOB');
    assert.equal(await description.inputValue(), 'Print replacement decals');
    await subcategory.selectOption('');
    assert.equal(await riderNumber.isVisible(), true);
    assert.equal(await categoryPicker.isVisible(), true);
    assert.equal(await description.isDisabled(), true);
    await subcategory.selectOption('PARTS_JOB');
    await Promise.all([
      page.waitForResponse(response => response.url().endsWith('/save_item.php')),
      form.getByRole('button', {name:'Save', exact:true}).click()
    ]);
    assert.match(savedItem, /name="graphics_subcategory"\r?\n\r?\nPARTS_JOB/);
    assert.match(savedItem, /name="production_description"\r?\n\r?\nPrint replacement decals/);
    assert.doesNotMatch(savedItem, /name="spec_graphics_number"/);
    assert.equal(await page.locator('.custom-add-item-form [name="title"]').isDisabled(), true, 'Assignment does not enable adding products');

    for (const fixture of ['ui_unassigned','ui_exported']) {
      await load(fixture);
      assert.equal(await noteFields.count(), 0);
      assert.equal(await title.isDisabled(), true, fixture);
      assert.equal(await subcategory.count(), 0, fixture);
      assert.equal(await form.locator('button[type="submit"]').first().isDisabled(), true, fixture);
    }
    await load('ui_manager');
    assert.match(await form.getAttribute('action'), /save_item\.php$/);
    assert.equal(await title.isEnabled(), true);
    assert.equal(await noteFields.count(), 0);
    assert.equal(await page.locator('.custom-note-compose [name="note_body"]').count(), 1);

    // Opening from the list and changing assignment must refresh permissions immediately.
    await load('ui_list');
    const takeButtons = page.getByRole('button', {name:'Take', exact:true});
    assert.equal(await takeButtons.count(), 0, 'Take should not appear in the order list');
    await page.locator('.custom-order-table-row[data-order-id="123"]').click();
    await form.waitFor();
    assert.equal(await title.isDisabled(), true);
    assert.equal(await takeButtons.count(), 1, 'Only the order header should show Take');
    const headerTake = page.locator('.custom-order-header-assigned[data-custom-assigned-cell="123"]').getByRole('button', {name:'Take', exact:true});
    await headerTake.click();
    await page.waitForFunction(() => document.querySelector('#custom-item-inline-edit-456 [name="title"]')?.disabled === false);
    assert.equal(await noteFields.count(), 0);
    await page.locator('[data-custom-assigned-cell="123"] .custom-order-assigned-avatar-wrap').first().hover();
    page.once('dialog', dialog => dialog.accept());
    await page.locator('[data-custom-assigned-cell="123"] .custom-order-remove-assignment-btn').first().click();
    await page.waitForFunction(() => document.querySelector('#custom-item-inline-edit-456 [name="title"]')?.disabled === true);
    await headerTake.waitFor();
    assert.equal(await takeButtons.count(), 1, 'Removing the assignment should restore Take only in the order header');
    assert.equal(await noteFields.count(), 0);
    assert.ok(detailLoads >= 3, 'Details must reload after assignment and removal');
    assert.deepEqual(errors, []);
    console.log('custom_order_item_note_ui: OK');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
