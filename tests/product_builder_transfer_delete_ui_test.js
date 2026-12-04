const {chromium}=require('playwright'),fs=require('fs'),assert=require('assert/strict');
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});
 try{
  const context=await browser.newContext({viewport:{width:1366,height:900}}),page=await context.newPage(),errors=[];
  page.on('pageerror',e=>errors.push(e.message));
  const make=(id,state='',extra={})=>({id,title:'Transfer to delete '+id,source_kind:id===62?'manual':'order',order_number:'ORDER-'+id,source_sku:'MANUAL-'+id,created_at:'2026-12-04 10:00:00',created_by:null,img_status:state||null,status:state==='skip'?'dismissed':'pending',product_id:null,version:1,snapshot:{category:{}},...extra});
  let rows=[make(61),make(62,'skip'),make(63,'gen'),make(64,'ready'),make(65,'ready',{status:'completed',product_id:801}),make(66,'ready',{status:'pending',product_id:802})],requests=[],mode='success',releaseDelete,accept=false,dialogs=[];
  page.on('dialog',async dialog=>{dialogs.push(dialog.message());if(accept)await dialog.accept();else await dialog.dismiss();});
  await context.route('**/scripts/product_builder/api.php?*',async route=>{
   const req=route.request(),url=new URL(req.url()),action=url.searchParams.get('action');
   if(action==='transfers'){
    const filters=(url.searchParams.get('img_filters')||'').split(','),q=url.searchParams.get('q')||'';
    const filtered=rows.filter(row=>(filters.includes(row.product_id||row.status==='completed'?'completed':row.img_status||'unset')||(q&&(row.product_id||row.status==='completed')))&&(!q||(row.title+' '+row.order_number).includes(q)));
    const size=Number(url.searchParams.get('per_page')),pages=Math.max(1,Math.ceil(filtered.length/size)),p=Math.min(pages,Number(url.searchParams.get('page')));
    return route.fulfill({json:{ok:true,rows:filtered.slice((p-1)*size,p*size),page:p,pages,total:filtered.length,per_page:size,from:filtered.length?(p-1)*size+1:0,to:Math.min(p*size,filtered.length)}});
   }
   if(action==='delete_transfer'){
    const data=JSON.parse(req.postData());requests.push(data);assert.equal(req.method(),'POST');assert.ok(req.headers()['x-csrf-token']);
    const row=rows.find(row=>row.id===data.id);assert.equal(data.version,row.version);
    if(mode==='denied')return route.fulfill({status:403,json:{ok:false,error:'You do not have permission to perform this action.'}});
    if(mode==='stale'){row.version++;return route.fulfill({status:422,json:{ok:false,error:'Another user has changed this transfer. Reload it and try again.'}});}
    if(mode==='hold')await new Promise(resolve=>{releaseDelete=resolve;});
    rows=rows.filter(row=>row.id!==data.id);return route.fulfill({json:{ok:true,id:data.id}});
   }
   throw Error('Unexpected API '+action);
  });
  const base='http://localhost/darkscrub/.cache/product-builder/';
  for(const fixture of ['transfers-viewer.html','transfers-editor.html']){
   await page.goto(base+fixture);await page.locator('[data-transfer-row="61"]').waitFor();assert.equal(await page.locator('[data-transfer-delete]').count(),0,'Regular users and product managers cannot delete.');
  }
  await page.goto(base+'transfers-deleter.html');await page.locator('[data-transfer-delete="61"]').waitFor();
  assert.equal(await page.locator('[data-transfer-delete]').count(),4);assert.equal(await page.locator('[data-transfer-prepare]').count(),0,'Deletion exception grants no product editing access.');
  await page.locator('[data-transfer-delete="61"]').click();assert.equal(requests.length,0);assert.match(dialogs.at(-1),/Transfer to delete 61/);assert.match(dialogs.at(-1),/ORDER-61/);assert.equal(await page.locator('[data-transfer-row="61"]').count(),1);
  accept=true;mode='denied';await page.locator('[data-transfer-delete="61"]').click();await page.waitForFunction(()=>document.querySelector('#pb-message').textContent.includes('permission')&&!document.querySelector('[data-transfer-delete="61"]').disabled);
  assert.equal(await page.locator('[data-transfer-row="61"]').count(),1);
  mode='stale';await page.locator('[data-transfer-delete="61"]').click();await page.waitForFunction(()=>document.querySelector('#pb-message').textContent.includes('Another user')&&!document.querySelector('[data-transfer-delete="61"]').disabled);
  mode='hold';const before=requests.length;await page.locator('[data-transfer-delete="61"]').click();await page.waitForFunction(()=>document.querySelector('[data-transfer-delete="61"]').disabled);
  await page.locator('[data-transfer-delete="61"]').evaluate(button=>button.click());assert.equal(requests.length,before+1,'Pending deletion cannot be double-submitted.');releaseDelete();
  await page.waitForFunction(()=>!document.querySelector('[data-transfer-row="61"]'));assert.equal(requests.at(-1).version,2,'Retry uses refreshed record version.');
  mode='success';await page.locator('[data-transfer-delete="62"]').click();await page.waitForFunction(()=>!document.querySelector('[data-transfer-row="62"]'));assert.match(dialogs.at(-1),/MANUAL-62/);
  await page.locator('[data-transfer-filter="completed"]').check();await page.locator('[data-transfer-row="65"]').waitFor();assert.equal(await page.locator('[data-transfer-row="65"] [data-transfer-delete],[data-transfer-row="66"] [data-transfer-delete]').count(),0);
  const bounds=await page.locator('[data-transfer-row="63"] td').last().boundingBox();assert.ok(bounds.x+bounds.width<=1366,'Delete icon remains within the existing actions column.');
  await page.locator('#pb-saved-products').screenshot({path:'.cache/product-builder/transfer-delete-actions.png'});
  rows=Array.from({length:26},(_,i)=>make(100+i));await page.goto(base+'transfers-deleter.html');await page.locator('[data-transfer-delete="100"]').waitFor();
  await page.locator('[data-list-page-size]').first().selectOption('25');await page.waitForFunction(()=>document.querySelector('[data-list-page-count]').textContent.includes('2'));
  await page.locator('[data-list-page="next"]').first().click();await page.locator('[data-transfer-delete="125"]').waitFor();await page.locator('[data-transfer-delete="125"]').click();
  await page.waitForFunction(()=>document.querySelector('[data-list-page-number]').value==='1'&&!document.querySelector('[data-list-page-number]').disabled);assert.equal(await page.locator('[data-transfer-delete]').count(),25);
  rows=[make(71,'ready',{source_kind:'manual'})];await page.goto(base+'i18n-transfers-sk.html');await page.locator('[data-transfer-delete="71"]').waitFor();
  assert.equal(await page.locator('[data-transfer-delete="71"]').getAttribute('title'),'Vymazať transfer');
  const adminBounds=await page.locator('[data-transfer-row="71"] td').last().boundingBox();assert.ok(adminBounds.x+adminBounds.width<=1366,'Builder, manual edit and delete all remain on screen for superadmin.');
  await page.locator('#pb-saved-products').screenshot({path:'.cache/product-builder/transfer-delete-actions-admin.png'});
  await page.locator('[data-transfer-delete="71"]').click();await page.waitForFunction(()=>document.querySelector('#pb-message').textContent==='Transfer bol vymazaný.');
  assert.match(dialogs.at(-1),/Natrvalo vymazať tento transfer/);assert.equal(await page.locator('[data-transfer-row]').count(),0);
  assert.deepEqual(errors,[]);
  console.log('Transfer delete UI: role visibility, deletion-only exception, cancel, CSRF, failure/stale retry, duplicate guard, protected completed rows, automatic/manual sources, pagination, SK/EN and compact layout OK.');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
