import io,json,re,sys
from pathlib import Path
from collections import Counter
import openpyxl
raw=Path(sys.argv[1]).read_bytes(); book=openpyxl.load_workbook(io.BytesIO(raw),data_only=True)
result=[]
for sheet in book:
    if not re.search(r'25|26',sheet.title):continue
    found=[]
    for row in sheet.iter_rows(max_row=min(sheet.max_row,45),max_col=38):
        for cell in row:
            diagonal=cell.border.diagonal
            if not diagonal or not diagonal.style or not (cell.border.diagonalUp or cell.border.diagonalDown):continue
            found.append({'cell':cell.coordinate,'value':str(cell.value or '').strip(),'up':bool(cell.border.diagonalUp),'down':bool(cell.border.diagonalDown),
                'label':str(sheet.cell(cell.row,1).value or ''),'nearby':[(sheet.cell(r,c).coordinate,str(sheet.cell(r,c).value or '').strip())
                    for r in range(max(1,cell.row-1),min(cell.row+2,46)) for c in range(max(1,cell.column-1),min(cell.column+3,39))
                    if sheet.cell(r,c).value is not None]})
    if found:result.append({'sheet':sheet.title,'transitions':found})
Path(__file__).with_name('source-transitions.json').write_text(json.dumps(result,indent=2)+'\n',encoding='utf-8')
print(json.dumps(result,ensure_ascii=True))
