import { FileBlob, SpreadsheetFile } from '@oai/artifact-tool';
import fs from 'node:fs/promises';

const source = process.argv[2];
if (!source) throw new Error('Provide the source workbook path.');
const workbook = await SpreadsheetFile.importXlsx(await FileBlob.load(source));
if (process.argv[3] === '--render') {
  const sheetName = process.argv[4];
  const range = process.argv[5];
  const output = process.argv[6];
  const png = await workbook.render({ sheetName, range, scale: 1.5 });
  await fs.writeFile(output, new Uint8Array(await png.arrayBuffer()));
  console.log(JSON.stringify({ sheetName, range, output }));
  process.exit(0);
}
const inspection = await workbook.inspect({
  kind: 'sheet', include: 'id,name', maxChars: 12000,
  tableMaxRows: 5, tableMaxCols: 8, tableMaxCellChars: 90,
});
console.log(inspection.ndjson);
const sheets = inspection.ndjson.split('\n').filter(Boolean).map(line => JSON.parse(line)).filter(record => record.kind === 'sheet');
for (const metadata of sheets.filter(sheet => /26|blank2|xmas/i.test(sheet.name))) {
  const sheet = workbook.worksheets.getItem(metadata.name);
  const values = sheet.getUsedRange().values;
  console.log(JSON.stringify({
    sheet: metadata.name, header: values[0], weekdaySample: values[1]?.slice(0, 10),
    rows: values.flatMap((row, index) => row[0] === null || row[0] === '' ? [] : [{ row: index + 1, label: row[0], examples: [...new Set(row.slice(1).filter(value => value !== null && value !== ''))].slice(0, 12) }]),
  }));
}
console.log(JSON.stringify({ januarySample: workbook.worksheets.getItem('JAN 26 ').getRange('A1:M23').values }));
