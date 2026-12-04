import fs from 'node:fs/promises';
import { FileBlob, SpreadsheetFile } from '@oai/artifact-tool';
const staging = 'F:/www/darkscrub/tmp/ebay-upload-fix-01a2320f';
const personFix=process.argv.includes('--person-fix');
const addDemo=process.argv.includes('--add-demo');
const source = 'F:/www/darkscrub/outputs/01a2320f-c7c0-75c2-bcd1-77a1d2224bdc/' + (addDemo ? 'G_Test00001_revise_enriched_v2.xlsx' : personFix ? 'G_Test00001_revise_enriched.xlsx' : 'G_Test00001_upload_test_SK.xlsx');
const wb = await SpreadsheetFile.importXlsx(await FileBlob.load(source));
const sheet = wb.worksheets.getItem('Listings');
if (addDemo) {
  const plan=JSON.parse(await fs.readFile(staging+'/add_demo_plan.json','utf8'));
  if (sheet.getRange('A5').values[0][0]!=='Revise') throw new Error('Expected Revise source');
  if (sheet.getRange('BL5').values[0][0]!=='EUResponsiblePerson') throw new Error('GPSR correction missing');
  if (process.argv.includes('--preview')) {
    for (const [name,range] of [['identity','A4:B5'],['title','E4:E5'],['price','K4:L5']]) {
      const png=await wb.render({sheetName:'Listings',range,scale:1.25,format:'png'});
      await fs.writeFile(staging+'/demo_before_'+name+'.png',new Uint8Array(await png.arrayBuffer()));
    }
    console.log(JSON.stringify({source:plan.source,previewReady:true}));
  } else {
    for (const [address,value] of Object.entries(plan.cells)) sheet.getRange(address).values=[[value]];
    for (const [col,width] of Object.entries(plan.columnWidths)) sheet.getRange(col+'4:'+col+'5').format.columnWidth=width;
    wb.recalculate();
    for (const [address,value] of Object.entries(plan.cells)) {
      if ((sheet.getRange(address).values[0][0] ?? null)!==value) throw new Error('Unexpected value: '+address);
    }
    for (const [name,range] of [['identity','A4:B5'],['title','E4:E5'],['price','K4:L5'],['format','P4:Q5'],['itemid','BV4:BV5']]) {
      const png=await wb.render({sheetName:'Listings',range,scale:1.25,format:'png'});
      await fs.writeFile(staging+'/demo_after_'+name+'.png',new Uint8Array(await png.arrayBuffer()));
    }
    await (await SpreadsheetFile.exportXlsx(wb)).save(staging+'/authored_add_demo.xlsx');
    console.log(JSON.stringify({authored:true,action:'Add',sku:plan.newSKU,titleLength:plan.titleLength}));
  }
} else if (personFix) {
  const old=sheet.getRange('BL5').values[0][0];
  if (old!=='EU Responsible Person') throw new Error('Unexpected responsible person type: '+old);
  if (process.argv.includes('--preview')) {
    const png=await wb.render({sheetName:'Listings',range:'BK4:BM5',scale:1.5,format:'png'});
    await fs.writeFile(staging+'/person_before.png',new Uint8Array(await png.arrayBuffer()));
    console.log(JSON.stringify({header:sheet.getRange('BL4').values[0][0],old,previewReady:true}));
  } else {
    sheet.getRange('BL5').values=[['EUResponsiblePerson']];
    wb.recalculate();
    if (sheet.getRange('BL5').values[0][0]!=='EUResponsiblePerson') throw new Error('Type fix did not persist');
    const png=await wb.render({sheetName:'Listings',range:'BK4:BM5',scale:1.5,format:'png'});
    await fs.writeFile(staging+'/person_after.png',new Uint8Array(await png.arrayBuffer()));
    await (await SpreadsheetFile.exportXlsx(wb)).save(staging+'/authored_person_fixed.xlsx');
    console.log(JSON.stringify({fixed:'Listings!BL5',value:'EUResponsiblePerson'}));
  }
} else if (process.argv.includes('--preview')) {
  console.log((await wb.inspect({kind:'region', sheetId:'Listings', range:'AN4:AV5', maxChars:2500, tableMaxCols:9})).ndjson);
  const png = await wb.render({sheetName:'Listings', range:'AN4:AV5', scale:1.5, format:'png'});
  await fs.writeFile(staging + '/enrich_before.png', new Uint8Array(await png.arrayBuffer()));
  console.log('Before preview ready');
} else {
  const plan = JSON.parse((await fs.readFile(staging + '/enrichment_plan.json','utf8')).replace(/^\uFEFF/,''));
  const last = plan.lastColumn;
  for (const [address,value] of Object.entries(plan.cells)) {
    if (/[A-Z]+4$/.test(address)) sheet.getRange(address).copyFrom(sheet.getRange('AN4'),'all');
    sheet.getRange(address).values = [[value]];
  }
  for (let i=0;i<plan.addedColumns.length;i++) {
    let n=74+i,c='';
    for (;n>0;n=Math.floor((n-1)/26)) c=String.fromCharCode(65+(n-1)%26)+c;
    const [header,value]=plan.addedColumns[i];
    sheet.getRange(c+'4:'+c+'5').format.columnWidth = Math.max(20,header.length*1.12+3,String(value).length+3);
  }
  for (const [col,width] of Object.entries(plan.columnWidths)) sheet.getRange(col+'4:'+col+'11').format.columnWidth=width;
  sheet.getRange('BV5:BW5').setNumberFormat('@');
  sheet.getRange('BH5').setNumberFormat('@');
  sheet.getRange('BS5').setNumberFormat('@');
  wb.recalculate();
  for (const [address,value] of Object.entries(plan.cells)) {
    const actual=sheet.getRange(address).values[0][0];
    if ((actual ?? null)!==value) throw new Error(address+': '+JSON.stringify(actual)+' != '+JSON.stringify(value));
  }
  for (const [name,range] of [['specifics','AN4:AV5'],['manufacturer','BA4:BI5'],['added','BV4:CD5'],['compatibility','F4:G11']]) {
    const png=await wb.render({sheetName:'Listings',range,scale:1.25,format:'png'});
    await fs.writeFile(staging+'/enrich_'+name+'.png',new Uint8Array(await png.arrayBuffer()));
  }
  await (await SpreadsheetFile.exportXlsx(wb)).save(staging+'/authored_enriched.xlsx');
  console.log(JSON.stringify({authored:true,changedCells:Object.keys(plan.cells).length,lastColumn:last}));
}

