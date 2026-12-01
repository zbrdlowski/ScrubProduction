const {chromium}=require('playwright'),assert=require('assert/strict');
(async()=>{
 const browser=await chromium.launch({channel:'chrome',headless:true});
 try{
  const context=await browser.newContext({viewport:{width:1820,height:1050}}),page=await context.newPage(),errors=[];
  page.on('pageerror',e=>errors.push(e.message));
  const owners=[
   {created_by:101,owner_name:'Anna Nováková',owner_photo:'avatars/test owner.png'},
   {created_by:102,owner_name:'Peter Tester',owner_photo:null},
   {created_by:103,owner_name:'Eva Broken',owner_photo:'missing-owner.png'},
   {created_by:999,owner_name:null,owner_photo:null},
   {created_by:null,owner_name:null,owner_photo:null}
  ];
  const products=owners.map((owner,i)=>({...owner,id:801+i,name:'Graphics ARTLEX ST For KTM EXC 2008-2011 '+i,sku:'G_OWNER_'+i,bundle_type:'G',category_kind:'specific',brand:'KTM',model:'EXC',year_range:'2008-2011',modelcode:'TEST',recommended_price:'149.90',recommended_currency:'EUR',component_count:1,created_at:'2026-11-30 10:00:00',version:1,img_status:'R'}));
  let transfers=owners.map((owner,i)=>({...owner,id:61+i,title:products[i].name,order_number:'ORDER-'+i,source_sku:'SOURCE-'+i,source_kind:i===1?'manual':'order',created_at:'2026-11-30 10:00:00',status:'pending',img_status:'ready',product_id:null,version:1,snapshot:{category:{brand:'KTM',model:'EXC',year_range:'2008-2011',modelcode:'TEST'}}}));
  await context.route('**/images/avatars/test%20owner.png',route=>route.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><circle cx="32" cy="23" r="12" fill="#b47c64"/><path d="M18 64V48a14 14 0 0 1 28 0v16" fill="#527687"/></svg>'}));
  await context.route('**/images/missing-owner.png',route=>route.fulfill({status:404,body:''}));
  await context.route('**/scripts/product_builder/api.php?*',async route=>{
   const req=route.request(),action=new URL(req.url()).searchParams.get('action');let body={ok:true};
   if(action==='products')Object.assign(body,{rows:products,stats:{total:5,specific:5,universal:0},pagination:{page:1,per_page:100,total:5,pages:1,from:1,to:5}});
   else if(action==='transfers')Object.assign(body,{rows:transfers,total:5,page:1,pages:1,per_page:100,from:1,to:5,pending:5});
   else if(['categories','designs','boxes','models','model_catalogue'].includes(action))Object.assign(body,{rows:[],versions:[]});
   else if(action==='save_transfer_image'){
    const data=JSON.parse(req.postData()),row=transfers.find(row=>row.id===Number(data.id));row.img_status=data.img_status;row.version++;row.updated_by=102;body.transfer=row;
   }else throw Error('Unexpected API action '+action);
   await route.fulfill({json:body});
  });
  for(const lang of ['en','sk'])for(const mode of ['builder','listings','transfers']){
   await page.goto('http://localhost/darkscrub/.cache/product-builder/i18n-'+mode+'-'+lang+'.html');
   const rows=page.locator('.pb-product-row');await rows.first().waitFor();
   assert.equal(await rows.count(),5);assert.equal(await page.locator('.pb-products-table>thead th').count(),19,'No extra column is added.');
   const avatar=rows.first().locator('.pb-owner-avatar');await avatar.scrollIntoViewIfNeeded();
   assert.equal(await avatar.getAttribute('title'),(lang==='sk'?'Vlastník: ':'Owner: ')+'Anna Nováková');
   assert.equal(await avatar.getAttribute('aria-label'),await avatar.getAttribute('title'));
   await page.waitForFunction(()=>{const img=document.querySelector('.pb-owner-avatar img');return img&&img.complete&&img.naturalWidth>0;});
   assert.match(await avatar.locator('img').getAttribute('src'),/test%20owner\.png$/);
   assert.equal(await avatar.locator('span[aria-hidden]').isVisible(),false,'Fallback initials must not show through transparent photos.');
   assert.equal(await rows.nth(1).locator('.pb-owner-avatar').textContent(),'PT');
   await rows.nth(2).scrollIntoViewIfNeeded();await page.waitForFunction(()=>!document.querySelectorAll('.pb-product-row')[2].querySelector('.pb-owner-avatar img'));
   assert.equal(await rows.nth(2).locator('.pb-owner-avatar').textContent(),'EB');
   assert.equal(await rows.nth(2).locator('.pb-owner-avatar span[aria-hidden]').isVisible(),true,'Broken images still reveal their initials.');
   assert.equal(await rows.nth(3).locator('.pb-owner-avatar').getAttribute('title'),lang==='sk'?'Vlastník: Zamestnanec č. 999':'Owner: Employee #999');
   assert.equal(await rows.nth(4).locator('.pb-owner-avatar').getAttribute('title'),lang==='sk'?'Vlastník: Neznámy vlastník':'Owner: Unknown owner');
   if(mode==='transfers'){
    await page.selectOption('[data-transfer-img="61"]','gen');
    await page.waitForFunction(()=>document.querySelector('[data-transfer-row="61"]').dataset.transferState==='gen'&&!document.querySelector('[data-transfer-img="61"]').disabled);
    assert.equal(await avatar.getAttribute('title'),(lang==='sk'?'Vlastník: ':'Owner: ')+'Anna Nováková');
   }
   if(lang==='en')await page.locator('#pb-saved-products').screenshot({path:'.cache/product-builder/owner-avatars-'+mode+'.png'});
   await page.setViewportSize({width:1366,height:1000});
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'Avatar does not cause page overflow.');
   const bounds=await rows.first().locator('td').last().boundingBox();assert.ok(bounds.x+bounds.width<=1366,'Actions remain on screen.');
   await page.setViewportSize({width:1820,height:1050});
  }
  const safe=await page.evaluate(()=>{
   const node=document.createElement('div');node.innerHTML=window.productBuilderOwnerAvatar({created_by:1,owner_name:'<img src=x onerror=alert(1)>',owner_photo:'../private/file.png'});
   return {images:node.querySelectorAll('img').length,label:node.querySelector('.pb-owner-avatar').getAttribute('aria-label')};
  });
  assert.equal(safe.images,0);assert.match(safe.label,/<img src=x/);
  assert.deepEqual(errors,[]);
  console.log('Owner avatars: Builder/Listings/Transfers, SK/EN, current photo, initials/broken images, missing creators, safe markup, state changes and 1366px layout OK.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
