"""Read-only workbook profile, including styles needed for legacy shift codes."""
import hashlib, io, json, re, sys
from collections import Counter
from datetime import date, datetime, time
from pathlib import Path
import openpyxl

source=Path(sys.argv[1]); output=Path(sys.argv[2])
raw=source.read_bytes(); book=openpyxl.load_workbook(io.BytesIO(raw),data_only=True)
def value(v):
    return v.isoformat() if isinstance(v,(date,datetime,time)) else v
result={'source_sha256':hashlib.sha256(raw).hexdigest(),'sheets':[]}
for sheet in book:
    if not re.search(r'25|26',sheet.title): continue
    rows=list(sheet.iter_rows(max_row=min(sheet.max_row,90),max_col=min(sheet.max_column,42)))
    result['sheets'].append({'title':sheet.title,'size':[sheet.max_row,sheet.max_column],
        'headers':[[value(cell.value) for cell in row] for row in rows[:5]],
        'labels':[[row[0].row,value(row[0].value)] for row in rows if row[0].value is not None],
        'merges':[str(merge) for merge in sheet.merged_cells.ranges],
        'cells':[{'ref':cell.coordinate,'value':value(cell.value),'type':cell.data_type,
            'fill':str(cell.fill.fgColor.rgb) if cell.fill.fgColor.type=='rgb' else str(cell.fill.fgColor.index),
            'fill_type':cell.fill.fgColor.type,'format':cell.number_format,
            'bold':bool(cell.font.bold),'italic':bool(cell.font.italic),'comment':cell.comment.text if cell.comment else None}
            for row in rows for cell in row if cell.value is not None]})
output.write_text(json.dumps(result,ensure_ascii=False,indent=2,default=str)+'\n',encoding='utf-8')
print(json.dumps({'source_sha256':result['source_sha256'],'sheets':[{'title':s['title'],'size':s['size'],'labels':s['labels']} for s in result['sheets']]},ensure_ascii=True))
