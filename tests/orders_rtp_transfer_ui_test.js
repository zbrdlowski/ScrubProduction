const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

async function test(bootstrap) {
  const root = path.resolve(__dirname, '..');
  const browser = await chromium.launch({channel:'chrome', headless:true});
  try {
    const page = await browser.newPage({viewport:{width:1440,height:1000}});
    const errors = [], dialogs = [], statusRequests = [], transferRequests = [];
    const items = new Map([
      [11,{type:'G',status:'RTP_REQUIRED'}],
      [12,{type:'G',status:'RTP_REQUIRED',transferred:true}],
      [13,{type:'S',status:'RTP_REQUIRED'}],
      [14,{type:'F',status:'RTP_REQUIRED'}],
      [15,{type:'G',status:'RTP_REQUIRED'}],
      [16,{type:'G',status:'RTP_REQUIRED',unavailable:true}],
    ]);
    let failStatus = false, failTransfer = false, holdStatus = false, releaseStatus;
    let detailReads = 0;
    const detailHtml = () => '<table class="table"><tbody>' + [...items].map(([id,item]) => {
      const select = '<select class="item-status-select" data-item-id="'+id+'">' +
        ['RTP_REQUIRED','RTP_READY','RIP'].map(status => '<option value="'+status+'"'+(status===item.status?' selected':'')+'>'+status+'</option>').join('') + '</select>';
      return '<tr class="item-repeat-header-row"><th>Item '+id+'</th></tr><tr class="item-info-row" data-item-type="'+item.type+'">' +
        '<td style="display:none">'+select+'</td><td>'+select+'</td><td><input class="item-waiting-note" data-item-id="'+id+'" value="Saved note">' +
        '<input type="date" class="item-expected-date" data-item-id="'+id+'" value="2026-12-24"></td>' +
        '<td>'+(item.type==='G'?'<button type="button" class="btn-transfer-graphics" data-item-id="'+id+'" data-order-id="1" data-csrf="TEST-CSRF" data-can-open="1"'+(item.transferred||item.unavailable?' disabled':'')+'>'+(item.transferred?'Transferred':'Transfer')+'</button><small class="graphics-transfer-state"></small>':'')+'</td></tr>';
    }).join('') + '</tbody></table>';
    const wrap = profile => profile
      ? '<table><tbody><tr class="profile-order-detail-row" data-detail-for="1"><td>'+detailHtml()+'</td></tr></tbody></table>'
      : '<table><tbody><tr class="order-row" data-order-id="1"><td>Order 1</td></tr><tr><td><div class="detail-wrap" id="detail-1">'+detailHtml()+'</div></td></tr></tbody></table>';
    page.on('pageerror', error => errors.push(error.message));
    page.on('dialog', async dialog => { dialogs.push(dialog.message()); await dialog.accept(); });
    await page.route('**/*', async route => {
      const url = new URL(route.request().url());
      assert.equal(url.origin,'http://localhost','Only isolated local fixture requests');
      const relative = url.pathname.replace(/^\/darkscrub\//,'');
      if (relative === '.cache/orders-rtp-transfer/fixture.html') {
        // Match index.php: Bootstrap 5 in the head, shared actions, then another
        // jQuery and Bootstrap 4 before DOMContentLoaded. Bootstrap 5 registers
        // its jQuery modal plugin on DOMContentLoaded and becomes the active one.
        const headScripts = '<script src="js/jquery-3.6.0.min.js"></script>' +
          (bootstrap === 'mixed' ? '<script src="js/bootstrap.min.js"></script>' : '');
        const bodyScripts = '<script src="scripts/orders/order_detail_actions.js"></script>' +
          (bootstrap === 'mixed' ? '<script src="plugins/jquery/jquery.min.js"></script>' : '') +
          '<script src="plugins/bootstrap/js/bootstrap.bundle.min.js"></script>';
        return route.fulfill({contentType:'text/html',body:'<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><base href="/darkscrub/"><link rel="stylesheet" href="/darkscrub/dist/css/adminlte.min.css">'+headScripts+'</head><body class="dark-mode">'+wrap(url.searchParams.has('profile'))+bodyScripts+'</body></html>'});
      }
      if (relative === 'scripts/orders/update_item_status.php') {
        const data = Object.fromEntries(new URLSearchParams(route.request().postData()));
        statusRequests.push(data);
        if (holdStatus) { holdStatus=false; await new Promise(resolve => { releaseStatus=resolve; }); }
        if (failStatus) { failStatus=false; return route.fulfill({json:{success:false,message:'Status save failed'}}); }
        items.get(Number(data.item_id)).status=data.status;
        return route.fulfill({json:{success:true,order_id:1}});
      }
      if (relative === 'scripts/orders/get_order_detail.php') {
        detailReads++;
        return route.fulfill({json:{ok:true,html:detailHtml()}});
      }
      if (relative === 'scripts/orders/transfer_graphics.php') {
        const data = Object.fromEntries(new URLSearchParams(route.request().postData()));
        transferRequests.push(data);
        assert.equal(items.get(Number(data.item_id)).status,'RTP_READY','Transfer must follow the committed status');
        if (failTransfer) { failTransfer=false; return route.fulfill({status:422,json:{ok:false,error:'Retry this transfer.'}}); }
        items.get(Number(data.item_id)).transferred=true;
        return route.fulfill({json:{ok:true,transfer:{id:61,status:'pending'}}});
      }
      const file = path.resolve(root,relative);
      assert.ok(file.startsWith(root+path.sep) && !relative.endsWith('.php'),'Unexpected request '+relative);
      return route.fulfill({body:fs.readFileSync(file),contentType:relative.endsWith('.css')?'text/css':relative.endsWith('.js')?'application/javascript':'application/octet-stream'});
    });
    const load = async profile => {
      await page.goto('http://localhost/darkscrub/.cache/orders-rtp-transfer/fixture.html'+(profile?'?profile=1':''));
      assert.equal(await page.evaluate(() => $.fn.modal.Constructor.VERSION), bootstrap === 'mixed' ? '5.1.0' : '4.6.1');
    };
    const select = id => page.locator('.item-status-select[data-item-id="'+id+'"]:visible');
    const transfer = id => page.locator('.btn-transfer-graphics[data-item-id="'+id+'"]');
    const modal = page.locator('.graphics-transfer-prompt');
    const change = async (id,status) => {
      const loaded = page.waitForResponse(response => response.url().endsWith('/scripts/orders/get_order_detail.php'));
      await select(id).selectOption(status);
      await loaded;
      await page.waitForFunction(({id,status}) => [...document.querySelectorAll('.item-status-select[data-item-id="'+id+'"]')].every(node => node.value===status&&!node.disabled),{id,status});
    };
    const dismiss = async () => { await modal.getByRole('button',{name:'Netreba',exact:true}).click(); await modal.waitFor({state:'detached'}); };
    await load(false);
    holdStatus=true;
    const started = page.waitForRequest(request=>request.url().endsWith('/scripts/orders/update_item_status.php'));
    await select(11).selectOption('RTP_READY');
    await started;
    assert.equal(items.get(11).status,'RTP_REQUIRED');
    assert.equal(await modal.count(),0,'No prompt before status commit');
    assert.equal(transferRequests.length,0);
    while (!releaseStatus) await new Promise(resolve=>setTimeout(resolve,10));
    releaseStatus();
    await modal.waitFor({state:'visible'});
    assert.equal(await modal.getByRole('heading').textContent(),'Urobiť Transfer ?');
    assert.equal(await modal.locator('.graphics-transfer-exclamation').textContent(),'!');
    assert.equal(await modal.locator('.modal-content').evaluate(node=>getComputedStyle(node).backgroundColor),'rgb(185, 28, 28)');
    assert.deepEqual(await modal.getByRole('button').allTextContents(),['Transfer','Netreba']);
    const output=path.join(root,'.cache/orders-rtp-transfer',bootstrap);fs.mkdirSync(output,{recursive:true});
    await page.screenshot({path:path.join(output,'desktop.png')});
    await dismiss();
    assert.equal(transferRequests.length,0,'Netreba sends no transfer request');
    assert.equal(items.get(11).status,'RTP_READY');
    await change(11,'RTP_READY');assert.equal(await modal.count(),0,'No prompt on same-status save');
    await change(11,'RIP');assert.equal(await modal.count(),0,'No prompt for other status');
    for (const id of [12,13,14,16]) {
      await change(id,'RTP_READY');
      assert.equal(await modal.count(),0,'No prompt for transferred/unavailable/non-G item '+id);
    }
    const readsBeforeFailure=detailReads;
    failStatus=true;
    await select(11).selectOption('RTP_READY');
    await page.waitForFunction(()=>[...document.querySelectorAll('.item-status-select[data-item-id="11"]')].every(node=>!node.disabled));
    assert.equal(items.get(11).status,'RIP');assert.equal(detailReads,readsBeforeFailure);
    assert.equal(await modal.count(),0,'Failed save must not open the prompt');
    await change(11,'RTP_READY');
    await modal.waitFor({state:'visible'});
    const dialogsBefore=dialogs.length, statusesBefore=statusRequests.length;
    await modal.getByRole('button',{name:'Transfer',exact:true}).click();
    await page.waitForFunction(()=>document.querySelector('.btn-transfer-graphics[data-item-id="11"]').textContent.includes('Transferred'));
    assert.deepEqual(transferRequests,[{item_id:'11',order_id:'1',csrf:'TEST-CSRF'}]);
    assert.equal(dialogs.length,dialogsBefore,'The modal already confirms the transfer');
    assert.equal(statusRequests.length,statusesBefore,'Transfer must not resubmit or change status');
    assert.equal(items.get(11).status,'RTP_READY');assert.equal(await select(11).inputValue(),'RTP_READY');
    assert.equal(await transfer(11).isDisabled(),true);

    await load(true);
    await page.setViewportSize({width:390,height:844});
    await change(15,'RTP_READY');await modal.waitFor({state:'visible'});
    await page.screenshot({path:path.join(output,'mobile.png')});
    const bounds=await modal.locator('.modal-content').boundingBox();
    assert.ok(bounds.x>=0&&bounds.x+bounds.width<=390,'Modal fits on mobile');
    failTransfer=true;
    await modal.getByRole('button',{name:'Transfer',exact:true}).click();
    await page.waitForFunction(()=>document.querySelector('.btn-transfer-graphics[data-item-id="15"]').nextElementSibling.textContent==='Retry this transfer.');
    assert.equal(items.get(15).status,'RTP_READY');assert.equal(await select(15).inputValue(),'RTP_READY');
    assert.equal(await transfer(15).isEnabled(),true,'Original transfer button can retry');
    await transfer(15).click();
    await page.waitForFunction(()=>document.querySelector('.btn-transfer-graphics[data-item-id="15"]').textContent.includes('Transferred'));
    assert.equal(dialogs.at(-1),'Create a record in Transfer D-base from this Graphics item?');
    assert.equal(items.get(15).status,'RTP_READY');
    assert.deepEqual(errors,[]);
    console.log('Bootstrap '+bootstrap+' RTP transfer prompt: committed status, Netreba, Transfer, no duplicate confirmation/status write, same-status/non-G/transferred/unavailable guards, failed status/transfer, retry, Orders/Profile and mobile OK.');
  } finally { await browser.close(); }
}
(async () => {
  for (const bootstrap of ['mixed', '4']) await test(bootstrap);
})().catch(error=>{console.error(error);process.exitCode=1;});
