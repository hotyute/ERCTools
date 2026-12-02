from edit_core import base, read, release, root
import re
import tarfile
import xml.etree.ElementTree as ET

module_source = read('src/HubIcon.php')
names = set(re.findall(r"=> '([a-z][a-z0-9-]*)'", module_source.split('public static function')[0]))
for original in base.rglob('*'):
    if not original.is_file() or original.suffix not in ('.php', '.js'):
        continue
    source = read(original.relative_to(base))
    names.update(re.findall(r"(?:HubIcon::svg|\bicon)\(\s*'([a-z][a-z0-9-]*)'", source))
    names.update(re.findall(r"'icon_name' => '([a-z][a-z0-9-]*)'", source))
names.update("""
alarm arrow-bend-up-left arrow-bend-up-right arrow-circle-right binoculaRs bug-beetle calendar-x
check circle clipboard-text clock-countdown corners-in corners-out download-simple eraser
file-text film-strip flow-arrow folder-open flag funnel hand-coins hourglass image layout lock-key
magnifying-glass monitor music-notes note-pencil plus-circle printer repeat sparkle star star-fill
tag tray user-check user-minus users-three wrench
""".lower().split())
extra = set()
for module in ('account-creator', 'call-log', 'it-faults', 'development-tracker'):
    extra.update(re.findall(r"\['[^']+', '([a-z][a-z-]+)', '[a-z-]*'\]", read(f'views/{module}.php')))
names.update(extra)

with tarfile.open(release / 'phosphor-icons-core-2.1.1.tgz') as archive:
    license_text = archive.extractfile('package/LICENSE').read().decode('utf-8').strip()
    assert '--' not in license_text
    contents = [
        '<svg xmlns="http://www.w3.org/2000/svg">',
        '<!-- Phosphor Icons core 2.1.1 (https://phosphoricons.com/).',
        license_text,
        '-->',
        '<defs>',
    ]
    symbols = []
    missing = []
    for name in sorted(names):
        weight = 'fill' if name.endswith('-fill') else 'duotone'
        file = name if weight == 'fill' else name + '-duotone'
        try:
            svg = archive.extractfile(f'package/assets/{weight}/{file}.svg').read().decode('utf-8').strip()
        except KeyError:
            missing.append(name)
            continue
        start, markup = svg.split('>', 1)
        root_icon = ET.fromstring(svg)
        assert root_icon.get('viewBox') == '0 0 256 256', (name, start)
        assert len(root_icon), name
        contents.append(f'<symbol id="{name}" viewBox="0 0 256 256">{markup.removesuffix("</svg>")}</symbol>')
        symbols.append(name)
    if missing:
        raise ValueError(f'Missing upstream symbols: {missing}')
    contents.extend(['</defs>', '</svg>', ''])
    output = '\n'.join(contents)
    ET.fromstring(output)
    (root / 'public/assets/hub-icons.svg').write_bytes(output.encode('utf-8'))
    print(f'{len(symbols)} symbols, {len(output)} bytes')
