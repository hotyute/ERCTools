import io,json,sys
from pathlib import Path
from collections import Counter
import openpyxl
raw=Path(sys.argv[1]).read_bytes();book=openpyxl.load_workbook(io.BytesIO(raw),data_only=False)
result={}
for title in ['Jan 25','Feb25','April 25','May 25','SEP25','OCT 25','NOV25','DEC25','JAN 26 ','April 26']:
    sheet=book[title]
    formulas=[{'cell':cell.coordinate,'formula':cell.value} for row in sheet.iter_rows(max_row=50,max_col=42) for cell in row if cell.data_type=='f']
    ones=[cell.coordinate for row in sheet.iter_rows(max_row=30,max_col=38) for cell in row if cell.value==1 and not isinstance(cell.value,bool)]
    result[title]={'formulas':formulas,'literal_ones':ones}
Path(__file__).with_name('formulas.json').write_text(json.dumps(result,indent=2)+'\n',encoding='utf-8')
print(json.dumps({title:{'formulas':len(item['formulas']),'samples':item['formulas'][:4],'ones':item['literal_ones'][:12]} for title,item in result.items()}))
