"""Read-only extraction of January 2025-April 2026 legacy rota history.

Account/position decisions and any explicit conflicts are reviewed separately.
The original workbook is never saved or modified.
"""
from __future__ import annotations
import argparse,calendar,hashlib,importlib.util,io,json,re
from collections import Counter
from datetime import date,datetime,time,timedelta
from pathlib import Path
from types import SimpleNamespace
import openpyxl

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('legacy_rota',ROOT/'deploy/build-rota-workbook-import.py')
legacy=importlib.util.module_from_spec(spec);spec.loader.exec_module(legacy)
SOURCE_SHA=legacy.SOURCE_SHA256
SLOTS=[3,221,230,232,41,207,213,245,4,1]
LAYOUTS=[
 ('Jan 25',1,[4,6,8,10,12,14,16,18,20],None,None,[3]),
 ('Feb25',2,[4,6,8,10,12,14,16,18,20],22,24,[3]),
 ('March 25 ',3,[4,6,8,10,12,14,16,18,20],22,24,[3]),
 ('April 25',4,[4,6,8,10,12,14,16,18,20,22],24,26,[3]),
 ('May 25',5,[4,6,8,10,12,14,16,18,20,22],22,24,[3]),
 ('Jun 25',6,[4,6,8,10,12,14,16,18,20],22,24,[3]),
 ('july 25',7,[4,6,8,10,12,14,16,18,20,22],24,26,[3]),
 ('aug 25',8,[4,6,8,10,12,14,16,18,20,22],24,26,[3]),
 ('SEP25',9,[5,7,9,11,13,15,17,19,21,23],25,27,[4]),
 ('OCT 25',10,[5,7,9,11,13,15,17,19,21,23],25,27,[4]),
 ('NOV25',11,[5,7,9,11,13,15,17,19,21,23],25,27,[4]),
 ('DEC25',12,[5,7,9,11,13,15,17,19,21,23],26,30,[4,25]),
]

def text(value):
    if value is None or isinstance(value,bool):return ''
    if isinstance(value,time):return value.strftime('%H:%M')
    if isinstance(value,datetime):return value.strftime('%d %b %Y')
    if isinstance(value,float) and value.is_integer():return str(int(value))
    return str(value).strip()

def calendar_columns(sheet,year,month):
    days=calendar.monthrange(year,month)[1]
    candidates=[]
    for row in range(1,5):
        starts=[cell.column for cell in sheet[row] if not isinstance(cell.value,bool) and cell.value==1]
        for start in starts:
            if not all(sheet.cell(row,start+day-1).value==day for day in range(1,days+1)):continue
            for weekdays in range(1,5):
                if weekdays==row:continue
                if all(text(sheet.cell(weekdays,start+day-1).value).upper()[:3]==date(year,month,day).strftime('%a').upper() for day in range(1,days+1)):
                    candidates.append((row,weekdays,list(range(start,start+days))))
    if len(candidates)!=1:raise ValueError(f'{sheet.title}: cannot uniquely validate all calendar dates and weekdays: {candidates}')
    return candidates[0]

def parse(cell,slot):
    raw=text(cell.value);normal=re.sub(r'\s+','',raw).upper()
    normalized=normal.replace('/SC','/CS').rstrip('*')
    aliases={'COMPASIONATE':'C','COMPASSIONATE':'C','TRAINING':'T'}
    normalized=aliases.get(normalized,normalized)
    proxy=SimpleNamespace(value=normalized,fill=cell.fill,parent=cell.parent,coordinate=cell.coordinate)
    try:
        shift=legacy.parse_shift(proxy)
    except ValueError:
        if normalized not in ('XX','XXX','XXXX'):raise
        # Some early vacancies have no day/night colour. Keep their literal
        # text rather than inventing a day or night classification.
        shift=None
    if shift is None and re.fullmatch(r'H/[A-Z]{2,8}',normalized):
        shift=legacy.parse_shift(SimpleNamespace(value='H',fill=cell.fill,parent=cell.parent,coordinate=cell.coordinate))
        shift['display_code']=normalized
    if shift is None and normalized.endswith('/?'):
        shift=legacy.parse_shift(SimpleNamespace(value=normalized[:-2],fill=cell.fill,parent=cell.parent,coordinate=cell.coordinate))
        if shift:shift.update(pending_confirmation=True,display_code=normalized)
    # Office working times and Tony's timed cover are working Day shifts. The
    # literal source times stay in the shift note, including extra-duty marks.
    timed=bool(re.fullmatch(r'(?:D)?\d{1,2}[:.]\d{2}-?\d{1,2}[:.]\d{2}(?:/E)?',normal))
    if shift is None and timed and slot in (4,4394):
        shift=legacy.parse_shift(SimpleNamespace(value='D/E' if normal.endswith('/E') else 'D',fill=cell.fill,parent=cell.parent,coordinate=cell.coordinate))
    if shift and shift['type_code']=='A':shift['type_code']='NAW'
    if shift and normalized in ('A','A/?'):shift['display_code']='A/?' if normalized.endswith('/?') else 'A'
    return shift,timed

def extract(source):
    raw=source.read_bytes();digest=hashlib.sha256(raw).hexdigest()
    if digest!=SOURCE_SHA:raise ValueError('Workbook changed since inspection. Re-inspect before importing.')
    book=openpyxl.load_workbook(io.BytesIO(raw),data_only=True)
    cells=[];days=[];calendars=[];rows=[]
    for title,month,main_rows,john,tony,note_rows in LAYOUTS:
        sheet=book[title];header,weekdays,columns=calendar_columns(sheet,2025,month)
        calendars.append({'sheet':title,'year':2025,'month':month,'date_row':header,'weekday_row':weekdays,'first_column':columns[0]})
        main=list(zip(SLOTS,main_rows))
        # May has only nine permanent positions: row 22 is John's cover, not
        # the still-empty second office position.
        if title=='May 25':main=[(slot,row) for slot,row in main if row!=john]
        all_rows=[*main,*([(4398,john)] if john else []),*([(4394,tony)] if tony else [])]
        if title=='April 25':all_rows.append(('stewart_training',5))
        reserved={row for _,row in all_rows}|set(note_rows)
        for slot,row in all_rows:
            rows.append({'sheet':title,'month':month,'staff_id':slot,'row':row,'label':text(sheet.cell(row,1).value)})
            for day,column in enumerate(columns,1):
                cell=sheet.cell(row,column);raw_text=text(cell.value)
                notes=[];confirmed=False;source_notes=[]
                for below_row in [row+1,*([row+2] if title=='Jan 25' and slot==4 else [])]:
                    below=sheet.cell(below_row,column)
                    if below_row in reserved:
                        if title=='April 25' and slot==3 and below_row==5 and below.value is True:confirmed=True
                        continue
                    if below.value is True:confirmed=True
                    elif text(below.value):notes.append(text(below.value));source_notes.append({'cell':below.coordinate,'value':text(below.value)})
                if not raw_text and not notes:continue
                shift,timed=parse(cell,slot)
                record={'staff_id':slot,'shift_date':date(2025,month,day).isoformat(),'source_sheet':title,'source_cell':cell.coordinate,
                    'source_value':raw_text,'source_notes':source_notes,'source_fill':str(cell.fill.fgColor.rgb) if cell.fill.fgColor.type=='rgb' else None}
                if shift:
                    if timed:notes.insert(0,raw_text)
                    record.update(kind='shift',**shift,note='\n'.join(dict.fromkeys(notes)))
                    record['confirmed']=confirmed
                else:
                    record.update(kind='text',content='\n'.join(dict.fromkeys(part for part in [raw_text,*notes] if part)))
                cells.append(record)
        for day,column in enumerate(columns,1):
            notes=[];refs=[]
            for row in note_rows:
                cell=sheet.cell(row,column);value=text(cell.value)
                if value and value!='*' and not re.fullmatch(r'[DN]2[2-5]',value.upper()):notes.append(value);refs.append(cell.coordinate)
            if notes:days.append({'shift_date':date(2025,month,day).isoformat(),'note':'\n'.join(dict.fromkeys(notes)),'source_sheet':title,'source_cells':refs})
    reviewed=json.loads((ROOT/'database/imports/rota-history-2026.json').read_text(encoding='utf-8'))
    if reviewed['source_sha256']!=digest:raise ValueError('The reviewed 2026 extraction uses another workbook.')
    for record in reviewed['cells']:
        if record['shift_date']>'2026-04-30':continue
        record=dict(record)
        if record.get('type_code')=='A':record['type_code']='NAW'
        cells.append(record)
    days.extend(reviewed['day_notes'])
    keys=[(cell['staff_id'],cell['shift_date']) for cell in cells]
    if len(set(keys))!=len(keys):raise ValueError('Repeated target staff/date in source extraction.')
    counts={month:dict(Counter(cell['kind'] for cell in cells if cell['shift_date'].startswith(month))) for month in sorted({cell['shift_date'][:7] for cell in cells})}
    return {'format':'erc-hub-rota-history-2025-2026-v1','source_filename':source.name,'source_sha256':digest,
        'starts_on':'2025-01-01','ends_on':'2026-04-30','calendars':calendars,'rows':rows,'source_counts':counts,'cells':cells,'day_notes':days}

QUESTIONS={
 'james_identities':'Confirm whether the early and later 2025 James are one former person or two, separate from James Matt.',
 'april_10_conflict':'Choose the existing D or workbook DO for James Matt on 10 April 2026.',
 'april_training_notes':'Identify whether April 2025 early STEW-row visit/time notes belong to Stewart or Leroy.',
 'nick_november_cover':'Identify the owner of 16-19 November 2025 on the later Nick row.',
 'stuart_a_november':'Identify November 2025 occupants and Stuart A\'s start on the later Stuart A row.',
 'april_2026_unnamed_cover':'Identify 11-12 April 2026 night cover, or explicitly retain Unidentified Cover.',
 'carryover_policy':'Confirm whether each date\'s own month takes precedence over conflicting carryover columns.',
}

def digest(value):
    return hashlib.sha256(json.dumps(value,ensure_ascii=False,separators=(',',':')).encode('utf-8')).hexdigest()

SHIFT_FIELDS=('type_code','display_code','note','confirmed','extra_duty','shift_swap','pattern_changed','pending_confirmation')

def apply_reviewed_cells(cells,review):
    """Keep the source provenance when a reviewed cover or overlay is resolved."""
    for change in review.get('cell_changes',[]):
        found=[]
        for cell in cells:
            if cell['staff_id']!=change['staff_id'] or not change['starts_on']<=cell['shift_date']<=change['ends_on']:continue
            if cell['kind']!='shift':continue
            if change.get('type_codes') and cell['type_code'] not in change['type_codes']:continue
            found.append(cell['shift_date'])
            original={key:cell[key] for key in ('kind',*SHIFT_FIELDS) if key in cell}
            cell.setdefault('reviewed_changes',[]).append({'before':original,'reason':change['reason']})
            if change['operation']=='text':
                content=change.get('content_template','{source_value}').format(**cell)
                content='\n'.join(dict.fromkeys(part for part in [content,cell.get('note','')] if part))
                for field in SHIFT_FIELDS:cell.pop(field,None)
                cell.update(kind='text',content=content)
            elif change['operation']=='vacancy':
                cell['type_code']='XXN' if cell['type_code'] in ('N','XXN') else 'XX'
                cell['display_code']='XX'
                for flag in ('confirmed','extra_duty','shift_swap','pattern_changed','pending_confirmation'):cell[flag]=False
            else:raise ValueError('Unknown reviewed source-cell operation.')
        if len(found)!=change['expected_cells']:raise ValueError(f'Reviewed source cells changed: {change["reason"]}')
    for merge in review.get('merge_rows',[]):
        for incoming in list(cells):
            if incoming['staff_id']!=merge['from_staff_id']:continue
            target=next((cell for cell in cells if cell['staff_id']==merge['to_staff_id'] and cell['shift_date']==incoming['shift_date']),None)
            incoming['staff_id']=merge['to_staff_id']
            if target is None:continue
            if incoming['kind']=='shift':
                if target['kind']=='shift' and target['type_code'] not in ('XX','XXN'):raise ValueError('Two real shifts collide in a reviewed row merge.')
                if target['kind']=='text':incoming['note']='\n'.join(dict.fromkeys(part for part in [incoming['note'],target['content']] if part))
                incoming.setdefault('reviewed_changes',[]).append({'superseded_source':target,'reason':merge['reason']})
                cells.remove(target)
            else:
                field='note' if target['kind']=='shift' else 'content'
                target[field]='\n'.join(dict.fromkeys(part for part in [target[field],incoming['content']] if part))
                target.setdefault('source_notes',[]).append({'cell':incoming['source_cell'],'value':incoming['source_value']})
                target.setdefault('reviewed_changes',[]).append({'merged_source':incoming,'reason':merge['reason']})
                cells.remove(incoming)
    keys=[(cell['staff_id'],cell['shift_date']) for cell in cells]
    if len(set(keys))!=len(keys):raise ValueError('Reviewed source changes collided.')
    return cells

def finalise(draft,snapshot,review):
    """Bind source data to the inspected database and reviewed dated occupants.

    A draft can be rehearsed on isolated tables, but the live runner refuses it
    while any ownership question remains unanswered.
    """
    choices=review['choices']
    options={'james_identities':{'one_former_james','two_former_jameses'},'april_10_conflict':{'workbook_do','keep_current_d'},
        'april_training_notes':{'stewart','leroy','vacant_until_26'},'nick_november_cover':{'nick','jon','jon_as_text'},'carryover_policy':{'own_month','individual_corrections'}}
    for key,allowed in options.items():
        if choices.get(key) and choices[key] not in allowed:raise ValueError(f'Unknown reviewed choice: {key}')
    pending=[description for key,description in QUESTIONS.items() if not choices.get(key)]
    result=json.loads(json.dumps(draft))
    if choices.get('april_training_notes')=='leroy':
        by_key={(cell['staff_id'],cell['shift_date']):cell for cell in result['cells']}
        for cell in list(result['cells']):
            if cell['staff_id']!='stewart_training' or cell['shift_date']>='2025-04-25':continue
            if cell['kind']!='text':raise ValueError('An earlier training-row shift needs individual review.')
            target=by_key.get((3,cell['shift_date']))
            if target is None:
                cell['staff_id']=3
            else:
                field='note' if target['kind']=='shift' else 'content'
                target[field]='\n'.join(dict.fromkeys(part for part in [target[field],cell['content']] if part))
                target.setdefault('source_notes',[]).append({'cell':cell['source_cell'],'value':cell['source_value']})
                result['cells'].remove(cell)
    result['cells']=apply_reviewed_cells(result['cells'],review)
    people=review['people']
    def period(start,end,person):
        date.fromisoformat(start);date.fromisoformat(end)
        if end<start or start<draft['starts_on'] or end>draft['ends_on']:raise ValueError('A reviewed assignment escapes the source range.')
        details=people[person]
        if details.get('pending') and f'Unresolved occupant: {person}' not in pending:pending.append(f'Unresolved occupant: {person}')
        return {'starts_on':start,'ends_on':end,'user_id':details['user_id'],'display_name':details['display_name'],
            'team_label':details.get('team_label','ERC team'),'is_vacant':person=='vacant'}
    result['histories']=[{'staff_id':id,'starts_on':draft['starts_on'],'ends_on':draft['ends_on'],
        'segments':[period(*segment) for segment in segments]} for id,segments in review['histories']]
    result['new_staff']={}
    for key,definition in review['new_staff'].items():
        definition=dict(definition)
        records=[cell for cell in result['cells'] if cell['staff_id']==key]
        if not records:continue
        start=min(cell['shift_date'] for cell in records);end=max(cell['shift_date'] for cell in records)
        person=definition.pop('person')
        definition['assignments']=[period(start,end,person)]
        result['new_staff'][key]=definition
    staff={row['id']:row for row in snapshot['staff']}
    result['temporary_periods']=[]
    for id in (4394,4398):
        dates=sorted({cell['shift_date'] for cell in result['cells'] if cell['staff_id']==id})
        intervals=[]
        for day in dates:
            if intervals and date.fromisoformat(day)==date.fromisoformat(intervals[-1][1])+timedelta(days=1):intervals[-1][1]=day
            else:intervals.append([day,day])
        for start,end in intervals:
            result['temporary_periods'].append({'staff_id':id,'starts_on':start,'ends_on':end,'user_id':None,
                'display_name':staff[id]['display_name'],'team_label':'Temporary cover','is_vacant':False})
    result['overrides']=[]
    entries=sorted(({key:value for key,value in row.items() if key!='type_code'} for row in snapshot['entries']),key=lambda row:row['id'])
    if choices.get('april_10_conflict')=='workbook_do':
        before=next(row for row in entries if row['staff_id']==4 and row['shift_date']=='2026-04-10')
        if before['display_code']!='D':raise ValueError('The reviewed D conflict baseline changed.')
        result['overrides'].append({'staff_id':4,'shift_date':'2026-04-10','type_code':'DO','before':before})
    ids={cell['staff_id'] for cell in result['cells'] if isinstance(cell['staff_id'],int)}|{history['staff_id'] for history in result['histories']}
    result['staff_baselines']={str(id):staff[id] for id in sorted(ids)}
    result['assignment_baselines']={str(id):sorted([row for row in snapshot['assignments'] if row['staff_id']==id],key=lambda row:(row['starts_on'],row['id'])) for id in sorted(ids)}
    result['existing_entries_sha256']=digest(entries)
    result['existing_text_sha256']=digest(sorted(snapshot['text_notes'],key=lambda row:row['id']))
    result['existing_day_notes_sha256']=digest(sorted(snapshot['day_notes'],key=lambda row:row['shift_date']))
    result['expected_source_cells']=len(result['cells'])
    result['source_counts']={month:dict(Counter(cell['kind'] for cell in result['cells'] if cell['shift_date'].startswith(month))) for month in sorted({cell['shift_date'][:7] for cell in result['cells']})}
    result['reviewed_decisions']={**review['reviewed_decisions'],'choices':choices}
    result['unresolved_questions']=pending
    result['review_status']='draft' if pending else 'approved'
    return result

def main():
    parser=argparse.ArgumentParser(description=__doc__);parser.add_argument('workbook',type=Path);parser.add_argument('output',type=Path)
    parser.add_argument('--snapshot',type=Path);parser.add_argument('--review',type=Path)
    parser.add_argument('--allow-unresolved-preview',action='store_true')
    args=parser.parse_args();result=extract(args.workbook)
    if bool(args.snapshot)!=bool(args.review):parser.error('--snapshot and --review must be used together.')
    if args.review:
        result=finalise(result,json.loads(args.snapshot.read_text(encoding='utf-8-sig')),json.loads(args.review.read_text(encoding='utf-8-sig')))
        if result['unresolved_questions'] and not args.allow_unresolved_preview:raise ValueError('Ownership questions remain unanswered; refusing to create an approved import manifest.')
    args.output.parent.mkdir(parents=True,exist_ok=True);args.output.write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
    print(json.dumps({'cells':len(result['cells']),'day_notes':len(result['day_notes']),'months':result['source_counts'],'review_status':result.get('review_status','extraction-only'),'unresolved_questions':result.get('unresolved_questions',[])}))
if __name__=='__main__':main()
