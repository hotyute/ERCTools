import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { createHash } from 'node:crypto';
import { extractTripData } from '../database/build-sentryp-trip-data.mjs';
const manifest = JSON.parse(await fs.readFile(new URL('../database/imports/sentryp-trip-data-lmt-2026.json',import.meta.url),'utf8'));
assert.equal(manifest.records.length,653);
assert.equal(manifest.source_cells,662);
assert.deepEqual(manifest.counts,{hotels:258,agents:42,travel:197,coaches:138,experts:16,venues:2});
assert.equal(new Set(manifest.records.map(entry=>entry.source_key)).size,653);
assert.equal(manifest.records.filter(entry=>entry.warnings.length).length,2);
assert.deepEqual([...new Set(manifest.records.filter(entry=>entry.category==='travel').map(entry=>entry.subcategory))],['Airports','Airlines','Ferry Companies','Ferry Ports']);
assert(!manifest.records.some(entry=>['AIRPORTS','AIRLINES','FERRY COMPANIES','FERRY PORTS'].includes(entry.label)));
assert(manifest.records.some(entry=>entry.source_group==='France A-E' && entry.country==='France'));
const sample=extractTripData([{name:'Hotels',rows:[['UK A-P','UK Q-Z'],['Same Contact','Same Contact']]}]);
assert.equal(sample.records.length,2,'Do not merge distinct source cells because the text matches.');
assert(sample.records.every(entry=>entry.country==='UK'));
if(process.argv[2]) {
  const sheets=JSON.parse(await fs.readFile(process.argv[2],'utf8'));
  assert.deepEqual(extractTripData(sheets).records,manifest.records,'The supplied workbook extraction must exactly reconcile.');
  if(process.argv[3]) assert.equal(createHash('sha256').update(await fs.readFile(process.argv[3])).digest('hex'),manifest.source_sha256,'The original workbook must remain unchanged.');
}
console.log('Trip Data workbook reconciliation passed: 653 records / 662 source cells.');
