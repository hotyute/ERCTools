"""Recover the original report's watermark byte-for-byte; do not redraw the logo."""
from argparse import ArgumentParser
from base64 import b64decode
from hashlib import sha256
from html.parser import HTMLParser
from pathlib import Path
import struct

EXPECTED_SHA256 = '124a6b5d75e138537bdfe20b9c618d7ce57a29890d6ea20cbd4ae14ccb45f8b1'


class WatermarkParser(HTMLParser):
    def __init__(self):
        super().__init__()
        self.images = []

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'img' and 'watermark' in attrs.get('class', '').split():
            self.images.append(attrs.get('src', ''))


if __name__ == '__main__':
    parser = ArgumentParser(description=__doc__)
    parser.add_argument('original_html', type=Path)
    args = parser.parse_args()
    original = WatermarkParser()
    original.feed(args.original_html.read_text(encoding='utf-8'))
    if len(original.images) != 1 or not original.images[0].startswith('data:image/png;base64,'):
        raise SystemExit('Expected exactly one embedded PNG watermark in the original template.')
    artwork = b64decode(original.images[0].split(',', 1)[1], validate=True)
    if sha256(artwork).hexdigest() != EXPECTED_SHA256:
        raise SystemExit('The original artwork differs from the verified report watermark.')
    if artwork[:8] != b'\x89PNG\r\n\x1a\n' or struct.unpack('>II', artwork[16:24]) != (315, 227) or artwork[25] != 6:
        raise SystemExit('Expected the original 315 x 227 RGBA artwork, including transparency.')
    output = Path(__file__).resolve().parents[1] / 'public/assets/ag-lockdown-watermark.png'
    if output.exists() and sha256(output.read_bytes()).hexdigest() != EXPECTED_SHA256:
        raise SystemExit('Refusing to overwrite different existing artwork.')
    output.write_bytes(artwork)
    print(f'Original transparent watermark recovered unchanged: {output.name} ({EXPECTED_SHA256}).')
