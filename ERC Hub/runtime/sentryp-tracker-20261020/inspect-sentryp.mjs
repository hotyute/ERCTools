import fs from 'node:fs/promises';
import { FileBlob, SpreadsheetFile } from '@oai/artifact-tool';

const source = 'C:/Users/hotyu/OneDrive/test/SENTRYP DATES.xlsx';
const book = await SpreadsheetFile.importXlsx(await FileBlob.load(source));
const [sheetName, range, output] = process.argv.slice(2);
if (sheetName && range) {
  console.log((await book.inspect({kind:'table',sheetId:sheetName,range,include:'values,formulas',
    maxChars:18000,tableMaxRows:40,tableMaxCols:15,tableMaxCellChars:200})).ndjson);
  if (output) {
    const preview = await book.render({sheetName,range,scale:1.5,format:'png'});
    await fs.writeFile(output,new Uint8Array(await preview.arrayBuffer()));
    console.log(JSON.stringify({preview:output}));
  }
} else {
  const overview = await book.inspect({kind:'sheet',include:'id,name',maxChars:10000});
  console.log(overview.ndjson);
  const sheets = overview.ndjson.split('\n').filter(Boolean).map(line=>JSON.parse(line)).filter(item=>item.kind==='sheet');
  const extracted = sheets.map(item=>({name:item.name,rows:book.worksheets.getItem(item.name).getRange(item.range).values}));
  await fs.writeFile(new URL('./source-values.json',import.meta.url),JSON.stringify(extracted,null,2));
  for (const sheet of extracted) {
    const entries = sheet.rows.map((cells,index)=>({row:index+1,cells})).filter(item=>item.row>1 && item.cells.slice(1,10).some((cell,index)=>index!==4 && cell!==null && cell!==''));
    console.log(JSON.stringify({sheet:sheet.name,rows:sheet.rows.length,headers:sheet.rows[0],entries:entries.length}));
  }
}
