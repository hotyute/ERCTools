"""Read source rota values, styles and annotations without modifying Excel."""
import hashlib
import io
import json
import sys
from collections import Counter
from pathlib import Path
import openpyxl

source_bytes = Path(sys.argv[1]).read_bytes()
book = openpyxl.load_workbook(io.BytesIO(source_bytes), data_only=True, read_only=False)
print(json.dumps({'source_sha256': hashlib.sha256(source_bytes).hexdigest()}))
for sheet in book:
    if '26' not in sheet.title and sheet.title not in ('xmas', 'blank2'):
        continue
    source_rows = list(sheet.iter_rows(max_row=80, max_col=38))
    counts = Counter(str(cell.value).strip() for row in source_rows for cell in row[1:] if cell.value is not None)
    profile = {'sheet': sheet.title, 'size': [sheet.max_row, sheet.max_column],
               'headers': [[cell.value for cell in row[:36]] for row in source_rows[:3]],
               'labels': [[row[0].row, row[0].value] for row in source_rows if row[0].value is not None],
               'comments': sum(cell.comment is not None for row in source_rows for cell in row),
               'merges': [str(merged) for merged in sheet.merged_cells.ranges],
               'values': counts.most_common(24)}
    if sheet.title in ('JAN 26 ', 'xmas'):
        profile['special_cells'] = [[cell.coordinate, cell.value, cell.fill.fgColor.rgb if cell.fill.fgColor.type == 'rgb' else None,
                                   cell.number_format, cell.comment.text if cell.comment else None]
                                  for row in source_rows[3:31] for cell in row[1:] if cell.value is not None
                                  and str(cell.value).strip().upper() not in ('D', 'N', 'L', 'XX', 'XXX', '')]
    print(json.dumps(profile, default=str, ensure_ascii=False))
