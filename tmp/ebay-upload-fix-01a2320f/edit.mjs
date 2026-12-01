import fs from 'node:fs/promises';
import { FileBlob, SpreadsheetFile } from '@oai/artifact-tool';
const source = 'F:/www/darkscrub/outputs/01a2320f-c7c0-75c2-bcd1-77a1d2224bdc/G_Test00001_upload_test.xlsx';
const staging = 'F:/www/darkscrub/tmp/ebay-upload-fix-01a2320f';
console.log('Importing upload test workbook');
const workbook = await SpreadsheetFile.importXlsx(await FileBlob.load(source));
const listings = workbook.worksheets.getItem('Listings');
const oldHeader = listings.getRange('A4').values[0][0];
console.log(JSON.stringify({A4: oldHeader, W5: listings.getRange('W5').values, AJ5: listings.getRange('AJ5').values}));
if (process.argv.includes('--preview')) {
  const before = await workbook.render({sheetName: 'Listings', range: 'A4:C5', scale: 1.5, format: 'png'});
  await fs.writeFile(staging + '/country_before.png', new Uint8Array(await before.arrayBuffer()));
  console.log('Original header preview saved');
} else {
  if (!process.argv.includes('--country-sk')) throw new Error('Country confirmation required');
  if (oldHeader !== '*Action(SiteID=eBayMotors|Country=US|Currency=USD|Version=1193)') throw new Error('Unexpected original header');
  const newHeader = oldHeader.replace('|Country=US|', '|Country=SK|');
  listings.getRange('A4').values = [[newHeader]];
  workbook.recalculate();
  console.log('Changed header', listings.getRange('A4').values);
  const after = await workbook.render({sheetName: 'Listings', range: 'A4:C5', scale: 1.5, format: 'png'});
  await fs.writeFile(staging + '/country_after.png', new Uint8Array(await after.arrayBuffer()));
  await (await SpreadsheetFile.exportXlsx(workbook)).save(staging + '/authored_country.xlsx');
  console.log('Authored workbook saved');
}
