from pathlib import Path
import hashlib
import re

root = Path.cwd()
package = root / 'runtime/hub-icons-20261120'
baseline = (package / 'base.sha256').read_text(encoding='utf-8')
originals = [line.split('  ', 1)[1] for line in baseline.splitlines()]
assert all(re.fullmatch(r'(?:src|views|public/assets)/[a-zA-Z0-9_./-]+', p) for p in originals)
ordered = ['public/assets/hub-icons.svg', 'src/HubIcon.php', *originals]
assert len(ordered) == len(set(ordered)) and all((root / p).is_file() for p in ordered)
for line in baseline.splitlines():
    digest, name = line.split('  ', 1)
    assert hashlib.sha256((package / 'base' / name).read_bytes()).hexdigest() == digest
    assert hashlib.sha256((root / name).read_bytes()).hexdigest() != digest, name
(package / 'files.txt').write_bytes(('\n'.join(ordered) + '\n').encode('utf-8'))
