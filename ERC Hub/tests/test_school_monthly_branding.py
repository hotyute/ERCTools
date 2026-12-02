"""Verify the original logo bytes and the rendered monthly-summary PDF structure."""
from pathlib import Path
from hashlib import sha256
import sys
from PIL import Image
from pypdf import PdfReader

root = Path(__file__).resolve().parents[1]
watermark = root / 'public/assets/ag-lockdown-watermark.png'
assert sha256(watermark.read_bytes()).hexdigest() == '124a6b5d75e138537bdfe20b9c618d7ce57a29890d6ea20cbd4ae14ccb45f8b1'
image = Image.open(watermark)
assert image.mode == 'RGBA' and image.size == (315, 227)
assert image.getpixel((0, 0))[3] == 0
assert image.getchannel('A').getextrema() == (0, 95)
if len(sys.argv) > 1:
    pdf = PdfReader(Path(sys.argv[1]))
    assert len(pdf.pages) == 6, 'The reference summary must still contain six pages, with no blank pages.'
    for page, landscape in zip(pdf.pages, [False, False, True, True, True, False]):
        width, height = float(page.mediabox.width), float(page.mediabox.height)
        expected = (841.89, 595.28) if landscape else (595.28, 841.89)
        assert abs(width - expected[0]) < 1.5 and abs(height - expected[1]) < 1.5, (width, height)
    assert 'UK School Lockdown' in pdf.pages[0].extract_text()
    assert 'July 2026' in pdf.pages[0].extract_text()
    text = pdf.pages[1].extract_text()
    for name in ['Coombeshead Academy', 'Hob Moor Grouville School', 'Hamd House School', 'Hob Moor Community Primary', 'Three Rivers Academy']:
        assert text.count(name) == 1, name
    assert 'School / College Incidents by Category' in pdf.pages[2].extract_text()
    assert 'Heat Map' in pdf.pages[-1].extract_text()
if len(sys.argv) > 2:
    smaller_paper = PdfReader(Path(sys.argv[2]))
    assert 'Incident Report Summary' in smaller_paper.pages[0].extract_text(), 'Print must start at the cover.'
    assert 'Heat Map' in smaller_paper.pages[-1].extract_text(), 'The print shell must not add a trailing sheet.'
if len(sys.argv) > 3:
    short_final = PdfReader(Path(sys.argv[3]))
    assert len(short_final.pages) == 6, 'A slightly shorter printable area must not create a seventh page.'
    final_text = short_final.pages[-1].extract_text()
    assert 'Heat Map' in final_text and 'Natural Earth' in final_text, 'The full heat map and its footer must fit on the last page.'
print('Original transparent artwork, alpha channel, six-page PDF, A4 orientations and complete report text passed.')
