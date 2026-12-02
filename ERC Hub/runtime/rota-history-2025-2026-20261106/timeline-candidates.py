import json,re
from collections import defaultdict
from pathlib import Path
base=Path(__file__).parent; data=json.loads((base/'draft-extraction.json').read_text(encoding='utf-8'))
groups=defaultdict(list)
for cell in data['cells']:
    if cell['shift_date']<'2026-01-01':groups[(cell['source_sheet'],cell['staff_id'])].append(cell)
rows={(r['sheet'],r['staff_id']):r for r in data['rows']}
result=[]
for key,cells in groups.items():
    if key[1] not in [221,232,41,207,213,245,4]:continue
    marker=[];vacancies=[];working=[]
    for cell in cells:
        value=cell['source_value'];short=re.sub(r'\s+','',value).lower()
        if short in ['stef','stew','stewart','jon','james','nick','ryan','stuarta','nat','lenny','mick'] or 'left' in short or 'notic' in short or 'leaving' in short:marker.append((cell['shift_date'],value))
        if cell.get('type_code') in ['D','N']:working.append(cell['shift_date'])
        if re.fullmatch(r'x{2,6}',value,re.I):vacancies.append(cell['shift_date'])
    result.append({'sheet':key[0],'staff_id':key[1],'label':rows[key]['label'],'first_work':min(working) if working else None,'last_work':max(working) if working else None,'markers':marker,'vacancies':vacancies})
(base/'timeline-candidates.json').write_text(json.dumps(result,indent=2)+'\n',encoding='utf-8')
for r in result:
    if r['sheet'] in ['April 25','july 25','aug 25','SEP25','OCT 25','NOV25','DEC25']:
        print(r['sheet'],r['staff_id'],repr(r['label']),r['first_work'],r['last_work'],'markers',r['markers'],'vacancies',r['vacancies'])
