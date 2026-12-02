import fs from 'node:fs/promises';
import { createHash } from 'node:crypto';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const categories = { Hotels: 'hotels', Agents: 'agents', TRAVEL: 'travel', Coaches: 'coaches', Experts: 'experts', venues: 'venues' };
const travelSections = { AIRPORTS: 'Airports', AIRLINES: 'Airlines', 'FERRY COMPANIES': 'Ferry Companies', 'FERRY PORTS': 'Ferry Ports' };
const columnName = index => { let name = ''; for (let n = index + 1; n; n = Math.floor((n - 1) / 26)) name = String.fromCharCode(65 + (n - 1) % 26) + name; return name; };
const text = value => value === null || value === undefined ? '' : String(value).trim();
const country = group => group === 'no name stated' ? '' : group.replace(/\s*:?\s+[A-Z]\s*-\s*[A-Z]\s*$/i, '').trim();

export function extractTripData(sheets) {
  const records = [], counts = {}, sourceCells = [];
  for (const sheet of sheets) {
    const category = categories[sheet.name];
    if (!category) throw new Error('Unexpected source sheet: ' + sheet.name);
    counts[category] = 0;
    let headers = sheet.rows[0].map(text), subtype = '';
    for (let r = category === 'travel' ? 0 : 1; r < sheet.rows.length; r++) {
      const values = sheet.rows[r], filled = values.map((value, c) => ({ value, c })).filter(item => text(item.value) !== '');
      if (!filled.length) continue;
      if (category === 'travel') {
        const heading = text(values[0]).toUpperCase();
        if (travelSections[heading] && filled.length === 1) { subtype = travelSections[heading]; continue; }
        if (text(values[0]) === 'Austria' && values.some(value => text(value) === 'USA')) { headers = values.map(text); continue; }
        if (!subtype || !headers.length) throw new Error('Travel data has no section or country header.');
      }
      if (category === 'venues') {
        const original = Object.fromEntries(filled.map(({ value, c }) => [columnName(c) + (r + 1), value]));
        const label = text(values[0]);
        if (!label) throw new Error('A venue has contact information without a name.');
        const numericPhone = typeof values[2] === 'number';
        records.push({ category, subcategory: '', country: '', label, details: text(values[5]), phone: text(values[2]),
          email: text(values[3]), website: text(values[1]), address: text(values[4]), notes: '',
          source_key: `lmt-20261106:${sheet.name}:A${r + 1}`, source_sheet: sheet.name, source_cell: `A${r + 1}:F${r + 1}`, source_group: '', source_values: original,
          warnings: numericPhone ? ['The phone was stored as a number in the workbook; a leading zero may be missing.'] : [] });
        sourceCells.push(...Object.keys(original).map(cell => sheet.name + '!' + cell)); counts[category]++;
        continue;
      }
      for (const { value, c } of filled) {
        const sourceCell = columnName(c) + (r + 1), details = text(value), group = headers[c] || '';
        if (!group) throw new Error('Entry has no country header: ' + sheet.name + '!' + sourceCell);
        const label = [...(details.split(/(?:\r?\n|,|\s+(?:tel(?:ephone)?|phone|mobile|OOH)\s*[:.-]?\s*|\s+(?=(?:\+|00|0\d{6})\d))/iu)[0].trim() || details)].slice(0, 180).join('');
        records.push({ category, subcategory: subtype, country: country(group), label, details, phone: '', email: '', website: '', address: '', notes: '',
          source_key: `lmt-20261106:${sheet.name}:${sourceCell}`, source_sheet: sheet.name, source_cell: sourceCell, source_group: group,
          source_values: { [sourceCell]: value }, warnings: [] });
        sourceCells.push(sheet.name + '!' + sourceCell); counts[category]++;
      }
    }
  }
  if (new Set(records.map(record => record.source_key)).size !== records.length || new Set(sourceCells).size !== sourceCells.length) throw new Error('An import source was used twice.');
  return { records, counts, source_cells: sourceCells.length };
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  const [valuesFile, workbookFile, outputFile] = process.argv.slice(2);
  if (!outputFile) throw new Error('Provide extracted values, original workbook and output paths.');
  const sheets = JSON.parse(await fs.readFile(valuesFile, 'utf8'));
  const data = extractTripData(sheets);
  const manifest = { import_key: 'sentryp_trip_data_lmt_20261106_v1', source_name: 'LMT Trips Data.xlsx',
    source_sha256: createHash('sha256').update(await fs.readFile(workbookFile)).digest('hex'), expected_records: data.records.length, ...data };
  await fs.writeFile(outputFile, JSON.stringify(manifest, null, 2) + '\n');
  console.log(JSON.stringify({ records: data.records.length, counts: data.counts, source_cells: data.source_cells,
    warnings: data.records.filter(record => record.warnings.length).length, source_sha256: manifest.source_sha256 }));
}
