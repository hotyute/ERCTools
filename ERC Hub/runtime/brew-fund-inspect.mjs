import fs from "node:fs/promises";
import path from "node:path";
import { FileBlob, SpreadsheetFile } from "@oai/artifact-tool";

const inputPath = "C:/Users/hotyu/OneDrive/Brew Fund Checks Record.xlsx";
const outputDir = "C:/Users/hotyu/source/repos/ERC Tools/ERC Hub/runtime/brew-fund-workbook";

await fs.mkdir(outputDir, { recursive: true });
const workbook = await SpreadsheetFile.importXlsx(await FileBlob.load(inputPath));

const compact = await workbook.inspect({
  kind: "workbook,sheet,table,definedName,drawing",
  maxChars: 20000,
  tableMaxRows: 12,
  tableMaxCols: 12,
  tableMaxCellChars: 120,
});
console.log("=== COMPACT INSPECT ===");
console.log(compact.ndjson ?? String(compact));

const sheetSummary = await workbook.inspect({
  kind: "sheet",
  include: "id,name",
  maxChars: 10000,
});
console.log("=== SHEETS ===");
console.log(sheetSummary.ndjson ?? String(sheetSummary));

const contributionStyles = await workbook.inspect({
  kind: "computedStyle",
  sheetId: "August 26",
  range: "A1:Q12",
  maxChars: 30000,
  options: { maxResults: 500 },
});
console.log("=== CONTRIBUTION STYLES ===");
console.log(contributionStyles.ndjson ?? String(contributionStyles));
await fs.writeFile(path.join(outputDir, "contribution-styles.ndjson"), contributionStyles.ndjson ?? String(contributionStyles));
for (let row = 3; row <= 12; row += 1) {
  const rowStyles = await workbook.inspect({
    kind: "computedStyle",
    sheetId: "August 26",
    range: `B${row}:Q${row}`,
    maxChars: 20000,
    options: { maxResults: 40 },
  });
  await fs.writeFile(path.join(outputDir, `contribution-row-${row}-styles.ndjson`), rowStyles.ndjson ?? String(rowStyles));
}

const sheets = workbook.worksheets.items ?? [];
for (let index = 0; index < sheets.length; index += 1) {
  const sheet = sheets[index];
  const used = sheet.getRange("A1:T59");
  const safeName = String(sheet.name ?? `Sheet${index + 1}`).replace(/[^a-z0-9_-]+/gi, "-");
  console.log(`=== USED RANGE ${index + 1}: ${sheet.name} ===`);
  const extracted = {
    address: used.address,
    values: used.values,
    formulas: used.formulas,
    displayFormulas: used.displayFormulas,
    numberFormat: used.format.numberFormat,
  };
  console.log(JSON.stringify(extracted));
  await fs.writeFile(path.join(outputDir, `${String(index + 1).padStart(2, "0")}-${safeName}.json`), JSON.stringify(extracted, null, 2));

  const preview = await workbook.render({
    sheetName: sheet.name,
    autoCrop: "all",
    scale: 1,
    format: "png",
  });
  const previewPath = path.join(outputDir, `${String(index + 1).padStart(2, "0")}-${safeName}.png`);
  await fs.writeFile(previewPath, new Uint8Array(await preview.arrayBuffer()));
  console.log(`RENDERED: ${previewPath}`);
}
