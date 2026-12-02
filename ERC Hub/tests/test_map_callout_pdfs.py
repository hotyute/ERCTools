"""Check labelled heatmap PDFs for A4 layout and complete, searchable labels."""
from pathlib import Path
import re
import sys
from pypdf import PdfReader

root = Path(__file__).resolve().parents[1]
for mode in ['standard', 'overflow']:
    pdf = PdfReader(root / f'tmp/pdfs/heatmap-labels-{mode}.pdf')
    assert len(pdf.pages) == 1 if mode == 'standard' else len(pdf.pages) > 1
    for page in pdf.pages:
        assert abs(float(page.mediabox.width) - 595.28) < 1.5
        assert abs(float(page.mediabox.height) - 841.89) < 1.5
        assert 'Heat Map' in page.extract_text()
    text = re.sub(r'\s+', '', ''.join(page.extract_text() for page in pdf.pages))
    count = 11 if mode == 'standard' else 36
    for index in range(1, count + 1):
        name = (f'Saint {"International Community and Technology " * 4}Academy {index}' if mode == 'overflow'
            else f'Example {"Secondary Academy" if index % 2 == 0 else "Community Primary School"} {index}')
        assert len(re.findall(re.escape(re.sub(r'\s+', '', name)) + r'(?!\d)', text)) == 1, name
        assert re.sub(r'\s+', '', f'Example Town {index}') in text
    print(f'{mode}: {len(pdf.pages)} A4 map page(s); all {count} school names and locations remain complete and searchable.')
