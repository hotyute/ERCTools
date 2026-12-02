"""Small read-only source views for reviewing historical position changes."""
import hashlib
import io
import json
import sys
from pathlib import Path
import openpyxl

raw = Path(sys.argv[1]).read_bytes()
book = openpyxl.load_workbook(io.BytesIO(raw), data_only=True)
print(json.dumps({'sha256': hashlib.sha256(raw).hexdigest()}))
for title, rows in [
    ('JAN 26 ', [3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 15, 16, 23, 24, 25, 26, 30, 34, 35]),
    ('FEB 26', [6, 7, 10, 11, 18, 19, 20, 21, 22, 23]),
    ('MARCH 26', [7, 8, 9, 10, 11, 12, 19, 20, 21, 22, 23, 24]),
    ('April 26', [6, 7, 10, 11, 18, 19, 20, 21, 22, 23]),
    ('MAY 26', [18, 19]), ('June 26', [19, 20]),
]:
    if len(sys.argv) > 2 and title.strip() != sys.argv[2].strip():
        continue
    sheet = book[title]
    start = next(c.column for c in sheet[1] if c.value == 1)
    result = []
    for row in rows:
        cells = []
        for col in range(start, min(start + 31, sheet.max_column + 1)):
            cell = sheet.cell(row, col)
            if cell.value is None or str(cell.value).strip() == '':
                continue
            colour = cell.fill.fgColor.rgb if cell.fill.fgColor.type == 'rgb' else str(cell.fill.fgColor.index)
            cells.append([int(sheet.cell(1, col).value), cell.coordinate, cell.value, colour])
        result.append({'row': row, 'label': sheet.cell(row, 1).value, 'cells': cells})
    print(json.dumps({'sheet': title, 'rows': result}, default=str, ensure_ascii=False))
