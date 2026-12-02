import json,re
from collections import Counter
from pathlib import Path
data=json.loads(Path(__file__).with_name('source-profile.json').read_text(encoding='utf-8'))
titles={'Jan 25','Feb25','March 25 ','April 25','May 25','Jun 25','july 25','aug 25','SEP25','OCT 25','NOV25','DEC25','JAN 26 ','FEB 26','MARCH 26','April 26'}
for sheet in data['sheets']:
    if sheet['title'] not in titles:continue
    cells=sheet['cells']
    print('\nSHEET',repr(sheet['title']))
    for r in range(1,min(sheet['size'][0],34)+1):
        row=[c for c in cells if int(re.search(r'\d+',c['ref'])[0])==r]
        if not row:continue
        nonbool=[c for c in row if c['value'] is not True and c['value'] is not False]
        name=next((c['value'] for c in row if c['ref']=='A'+str(r)),'')
        if r<5:
            print('HEADER',r,[(c['ref'],c['value']) for c in nonbool[:9]])
        elif nonbool:
            counts=Counter(str(c['value']).strip() for c in nonbool if not c['ref'].startswith('A'+str(r)))
            unusual=[(c['ref'],c['value']) for c in nonbool if not c['ref'].startswith('A'+str(r)) and str(c['value']).strip().upper() not in ['D','N','XX','XXX','L','SICK','TRUE','FALSE']]
            print('ROW',r,repr(name),'counts',counts.most_common(6),'notes',unusual[:14])
