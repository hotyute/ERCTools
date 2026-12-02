import fs from 'node:fs/promises';
import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { resolve } from 'node:path';

const text = value => value === null || value === undefined ? '' : String(value).trim();
const heading = value => text(value).toUpperCase().replace(/\s+/g, ' ');
const absent = value => ['', '-', 'NOT SPECIFIED', 'NOT KNOWN'].includes(heading(value));
export function excelDate(value) {
  if (typeof value !== 'number' || !Number.isFinite(value) || value < 40000 || value > 60000) return null;
  return new Date(Date.UTC(1899,11,30) + Math.floor(value)*86400000).toISOString().slice(0,10);
}
export function clockTime(value) {
  if (absent(value)) return null;
  let hours, minutes;
  if (typeof value === 'number' && value >= 0 && value < 1) {
    const total = Math.round(value*1440); hours = Math.floor(total/60); minutes = total%60;
  } else {
    const input = text(value).replace(/\s|HRS?$/gi,'').toUpperCase();
    const match = input.match(/^(\d{1,2}):(\d{2})(AM|PM)?$/) || input.match(/^(\d{1,2})(\d{2})(AM|PM)?$/);
    if (!match) throw new Error(`Unrecognised tracker time: ${text(value)}`);
    hours = Number(match[1]); minutes = Number(match[2]);
    if (match[3]) { if (hours < 1 || hours > 12) throw new Error('Invalid 12-hour time'); hours = hours%12+(match[3]==='PM'?12:0); }
  }
  if (hours > 23 || minutes > 59) throw new Error(`Invalid tracker time: ${text(value)}`);
  return `${String(hours).padStart(2,'0')}:${String(minutes).padStart(2,'0')}`;
}
const extraHeaders = {
  'LEAVING DATE':'outbound_date', 'LEAVING AIRPORT':'outbound_airport', 'FLIGHT NUMBER LEAVING':'outbound_flight',
  'ARRIVE TIME AIRPORT':'outbound_arrival', 'ACCOMMODATION':'accommodation', 'RETURN DATE':'return_date',
  'RETURN AIRPORT':'return_airport', 'RETURN FLIGHT NUMBER':'return_flight', 'RETURN ARRIVE TIME':'return_arrival',
  'ETA AT SCHOOL':'eta_school', 'CONTACTS AT LOCATION':'location_contacts', 'PHONE NUMBERS':'location_phones',
  'EMERGENCY NUMBER AT SCHOOL':'school_emergency', 'EMERGENCY NUMBER AT SCHOOL SLT OUT OF HOURS ESCALATION PLAN':'school_emergency',
  'KEY CONTACTS AT SCHOOL':'school_contacts',
};
export function extractTracker(sheets) {
  const rows = [], referenceCodes = new Map(), unplaced = [];
  for (const sheet of sheets) {
    const headers = sheet.rows[0].map(heading);
    const index = label => headers.indexOf(label);
    const value = (cells,label) => index(label)<0 ? null : cells[index(label)];
    let previous = null;
    sheet.rows.slice(1).forEach((cells,offset) => {
      const sourceRow = offset+2;
      if (index('SENTRYP LINK')===9 && /^[A-Z]{2,5}$/.test(text(cells[10])) && text(cells[11])) {
        referenceCodes.set(text(cells[10]),text(cells[11]));
      }
      const starts = excelDate(value(cells,'START DATE'));
      const ends = excelDate(value(cells,'END DATE'));
      if (!starts && !ends) {
        const note = index('SENTRYP LINK')===9 ? text(cells[9]) : '';
        if (note && !/^https?:/i.test(note)) {
          if (previous) previous.notes = [previous.notes,note].filter(Boolean).join('\n');
          else unplaced.push({sheet:sheet.name,row:sourceRow,note});
        }
        return;
      }
      if (!starts || !ends || ends<starts) throw new Error(`Check the date range in ${sheet.name}!${sourceRow}`);
      const warnings = [];
      const startTimeColumn = index('START TIME')>=0 ? index('START TIME') : index('LEAVING TIME')===2 ? 2 : -1;
      const endTimeColumn = index('END TIME')>=0 ? index('END TIME') : index('RETURN TIME')===4 ? 4 : -1;
      const startTime = startTimeColumn<0 ? null : clockTime(cells[startTimeColumn]);
      const endTime = endTimeColumn<0 ? null : clockTime(cells[endTimeColumn]);
      if (starts===ends && startTime && endTime && startTime>endTime) throw new Error(`Check the same-day times in ${sheet.name}!${sourceRow}`);
      const details = {};
      headers.forEach((label,column) => {
        let key = extraHeaders[label];
        if (label==='LEAVING TIME' && column!==startTimeColumn) key='outbound_time';
        if (label==='RETURN TIME' && column!==endTimeColumn) key='return_time';
        if (key && !absent(cells[column])) {
          details[key] = excelDate(cells[column]) || (typeof cells[column]==='number' && cells[column]<1 ? clockTime(cells[column]) : text(cells[column]));
        }
      });
      const rawUrl = text(value(cells,'SENTRYP LINK'));
      const url = rawUrl.match(/https:\/\/[^\s]+/i)?.[0] || null;
      if (url && new URL(url).hostname!=='trip.sentryp.com') throw new Error(`Unexpected tracking host in ${sheet.name}!${sourceRow}`);
      if (!url) warnings.push('No SenTryp tracking link was supplied.');
      const name = text(value(cells,'SCHOOL')) || null;
      const group = text(value(cells,'GROUP')) || null;
      if (!name && !group) throw new Error(`No school or party in ${sheet.name}!${sourceRow}`);
      const phone = value(cells,'MOBILE');
      if (typeof phone==='number') warnings.push('The mobile was a numeric spreadsheet cell; check the number and any missing leading zero.');
      const count = label => absent(value(cells,label)) ? null : Number(value(cells,label));
      const item = {
        source_key:`sentryp-2026:${sheet.name.trim().toLowerCase().replace(/\s+/g,'-')}:${sourceRow}`,
        source_sheet:sheet.name,source_row:sourceRow,group_name:group,school_name:name,
        destination:text(value(cells,'LOCATION'))||null,country:text(value(cells,'COUNTRY'))||null,
        start_date:starts,start_time:startTime,end_date:ends,end_time:endTime,
        finished:value(cells,'FINISHED')===true,tracking_url:url,
        leader_name:absent(value(cells,'NAME TEAM LEADER')) ? null : text(value(cells,'NAME TEAM LEADER')),
        leader_email:absent(value(cells,'EMAIL')) ? null : text(value(cells,'EMAIL')),
        leader_phone:absent(phone) ? null : text(phone),staff_count:count('AMOUNT OF STAFF'),student_count:count('AMOUNT OF STUDENTS'),
        details,notes:null,warnings,source_values:cells,
      };
      if (item.country?.toUpperCase()==='UK') item.country='UK';
      for (const key of ['staff_count','student_count']) if (item[key]!==null && (!Number.isInteger(item[key]) || item[key]<0)) throw new Error(`Check ${key} in ${sheet.name}!${sourceRow}`);
      rows.push(item); previous=item;
    });
  }
  if (unplaced.length) throw new Error(`Unattached source notes need review: ${JSON.stringify(unplaced)}`);
  return {rows,reference_codes:[...referenceCodes].map(([code,description])=>({code,description}))};
}

if (process.argv[1] && resolve(process.argv[1])===fileURLToPath(import.meta.url)) {
  const source = process.argv[2] || 'C:/Users/hotyu/OneDrive/test/SENTRYP DATES.xlsx';
  const values = process.argv[3] || 'runtime/sentryp-tracker-20261020/source-values.json';
  const output = process.argv[4] || 'database/imports/sentryp-tracker-2026.json';
  const {rows,reference_codes} = extractTracker(JSON.parse(await fs.readFile(values,'utf8')));
  const sourceSha256=createHash('sha256').update(await fs.readFile(source)).digest('hex');
  if(sourceSha256!=='89e8869d29d9e9a8f391627dd7406730613e212b9800f27ef47654760c2ebaa1') throw new Error('The source workbook has changed; inspect it again before building the import.');
  const manifest={schema_version:1,import_key:'sentryp_tracker_2026_v1',source_name:'SENTRYP DATES.xlsx',source_sha256:sourceSha256,timezone:'Europe/London',expected_rows:rows.length,reference_codes,rows};
  await fs.writeFile(output,JSON.stringify(manifest,null,2)+'\n');
  const bySheet={};for(const row of rows)bySheet[row.source_sheet]=(bySheet[row.source_sheet]||0)+1;
  console.log(JSON.stringify({rows:rows.length,by_sheet:bySheet,reference_codes:reference_codes.length,finished:rows.filter(row=>row.finished).length,
    missing_times:rows.filter(row=>!row.start_time||!row.end_time).length,with_extra_details:rows.filter(row=>Object.keys(row.details).length).length,
    notes:rows.filter(row=>row.notes).length,warnings:rows.filter(row=>row.warnings.length).length,duplicate_links:rows.length-new Set(rows.map(row=>row.tracking_url)).size,source_sha256:sourceSha256}));
}
