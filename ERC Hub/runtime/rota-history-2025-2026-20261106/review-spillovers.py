"""Inspect adjacent-month cells without changing the source or import plan."""
import importlib.util,json,calendar
from pathlib import Path
from datetime import date
import openpyxl
root=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('history',root/'deploy/build-rota-history-import.py')
history=importlib.util.module_from_spec(spec);spec.loader.exec_module(history)
source=Path('C:/Users/hotyu/OneDrive/test/August 2024 - December 2026.xlsx')
book=openpyxl.load_workbook(source,data_only=True)
draft=history.extract(source)
primary={(row['staff_id'],row['shift_date']):row for row in draft['cells']}
differences=[]
for title,month,main,john,tony,note_rows in history.LAYOUTS:
    sheet=book[title];header,weekday,columns=history.calendar_columns(sheet,2025,month)
    rows=[(slot,row) for slot,row in zip(history.SLOTS,main) if not(title=='May 25' and row==john)]
    rows.extend([(4398,john)] if john else []);rows.extend([(4394,tony)] if tony else [])
    for column in range(2,sheet.max_column+1):
        if column in columns:continue
        number=sheet.cell(header,column).value
        if isinstance(number,bool) or not isinstance(number,(int,float)) or not 1<=number<=31 or not float(number).is_integer():continue
        other_month=month-1 if column<columns[0] else month+1
        other_year=2025
        if other_month==0:other_month=12;other_year-=1
        if other_month==13:other_month=1;other_year+=1
        try:day=date(other_year,other_month,int(number))
        except ValueError:continue
        if not '2025-01-01'<=day.isoformat()<='2026-04-30':continue
        if history.text(sheet.cell(weekday,column).value).upper()[:3]!=day.strftime('%a').upper():continue
        for slot,row in rows:
            cell=sheet.cell(row,column);value=history.text(cell.value)
            if not value:continue
            prior=primary.get((slot,day.isoformat()))
            if prior and value.casefold().replace(' ','')==prior['source_value'].casefold().replace(' ',''):continue
            shift,_=history.parse(cell,slot)
            differences.append({'date':day.isoformat(),'staff_id':slot,'carry_sheet':title,'carry_cell':cell.coordinate,'carry_value':value,'carry_kind':'shift' if shift else 'text',
                'carry_type':shift['type_code'] if shift else None,'primary_sheet':prior['source_sheet'] if prior else None,'primary_value':prior['source_value'] if prior else None,'primary_type':prior.get('type_code') if prior else None})
out=Path(__file__).with_name('spillover-review.json');out.write_text(json.dumps(differences,indent=2)+'\n',encoding='utf-8')
print(json.dumps({'differences':len(differences),'actual_shift_type_conflicts':[row for row in differences if row['carry_type'] and row['primary_type'] and row['carry_type']!=row['primary_type']],
    'carry_text': [row for row in differences if row['carry_kind']=='text']}))
