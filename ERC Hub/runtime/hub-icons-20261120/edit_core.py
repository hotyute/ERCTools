from difflib import SequenceMatcher
from pathlib import Path
import re
import shutil

root = Path.cwd()
release = root / 'runtime/hub-icons-20261120'
base = release / 'base'
def read(path):
    original = base / path
    return (original if __name__ == '__main__' and original.exists() else root / path).read_bytes().decode('utf-8').replace('\r\n', '\n')

def save(path, updated):
    target = root / path
    original = target.read_bytes().decode('utf-8')
    old = original.splitlines(keepends=True)
    new = updated.splitlines(keepends=True)
    normalize = lambda lines: [line.removesuffix('\r\n') + '\n' if line.endswith('\r\n') else line for line in lines]
    if normalize(old) == new:
        return
    if not (base / path).exists():
        (base / path).parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(target, base / path)
    eol = '\r\n' if original.count('\r\n') * 2 >= original.count('\n') else '\n'
    output = []
    for opcode, start, end, first, last in SequenceMatcher(a=normalize(old), b=new, autojunk=False).get_opcodes():
        output.extend(old[start:end] if opcode == 'equal' else [line.replace('\n', eol) for line in new[first:last]])
    target.write_bytes(''.join(output).encode('utf-8'))
    print(path)

def replace(s, old, new, count=1):
    assert s.count(old) == count, (old[:125], s.count(old), count)
    return s.replace(old, new)

def sub(pattern, to, s, count=1, flags=0):
    updated, matches = re.subn(pattern, to, s, flags=flags)
    assert matches == count, (pattern[:110], matches, count)
    return updated

ns = r'ERCHub\HubIcon'
def svg(name, css=''):
    return f"<?= {ns}::svg('{name}'{', ' + repr(css) if css else ''}) ?>"
def module(name):
    return f"<?= {ns}::module('{name}') ?>"
view_require = "require_once dirname(__DIR__) . '/src/HubIcon.php';"
def require_view(source):
    if source.startswith('<?php\n'):
        if source.startswith('<?php\ndeclare(strict_types=1);'):
            return source.replace('declare(strict_types=1);\n', 'declare(strict_types=1);\n\n' + view_require + '\n', 1)
        return '<?php\n' + view_require + '\n' + source[len('<?php\n'):]
    return '<?php ' + view_require + ' ?>\n' + source

if __name__ == '__main__':
    p = 'src/SiteEditorRepository.php'
    s = read(p)
    s = replace(s, "require_once __DIR__ . '/PermissionRepository.php';", "require_once __DIR__ . '/PermissionRepository.php';\nrequire_once __DIR__ . '/HubIcon.php';")
    s = sub(r",\s*'icon'\s*=>\s*'[^']+',(?=\s*'url')", ',', s, count=39)
    s = replace(s, "$module['id'] = $id;", "$module['id'] = $id;\n                $module['icon'] = HubIcon::moduleName($id);")
    s = replace(s, "['kind' => 'link'];\n        }\n        return $items;", "['kind' => 'link', 'icon' => HubIcon::moduleName($id)];\n        }\n        return $items;")
    save(p, s)

    for p, section in {'resources':'resources', 'training-menu':'training-menu', 'logs':'logs', 'tools':'tools', 'sentryp':'sentryp'}.items():
        p = f'views/{p}.php'
        s = sub(r"(\$moduleEmptyIcon = )'[^']+'", lambda m: m[1] + repr(section), read(p))
        save(p, s)

    p = 'views/navigation-modules.php'
    s = require_view(read(p))
    s = replace(s, "<?= e($module['icon']) ?>", f"<?= $module['state'] === 'CUSTOM' ? e($module['icon']) : {ns}::svg($module['icon']) ?>")
    s = replace(s, "<?= e($moduleEmptyIcon ?? '◇') ?>", f"<?= {ns}::module($moduleEmptyIcon ?? '') ?>")
    s = replace(s, '<b aria-hidden="true">→</b>', svg('arrow-right'))
    save(p, s)

    p = 'views/admin-overview.php'
    s = require_view(read(p))
    s = replace(s, "<?= e($item['icon']) ?>", f"<?= ($item['state'] ?? '') === 'CUSTOM' ? e($item['icon']) : {ns}::svg($item['icon']) ?>")
    s = replace(s, '<span class="ui-chevron right" aria-hidden="true"></span>', svg('caret-right', 'admin-mode-section-arrow'))
    save(p, s)

    p = 'views/_admin-navigation.php'
    s = read(p)
    s = replace(s, '<span aria-hidden="true">☰</span>', svg('list'))
    s = replace(s, '<span aria-hidden="true">←</span>', svg('arrow-left'))
    s = replace(s, '<i aria-hidden="true">▦</i>', '<i aria-hidden="true">' + module('admin-overview') + '</i>')
    s = replace(s, "<?= e($item['icon']) ?>", f"<?= {ns}::svg($item['icon']) ?>")
    save(p, s)

    p = 'views/layout.php'
    s = require_view(read(p))
    menu_groups = dict(resources='resources', training_menu='training-menu', tools='tools', sentryp='sentryp', logs='logs')
    for key in menu_groups:
        label = 'sentryp-nav-label' if key == 'sentryp' else 'hub-nav-label-' + menu_groups[key]
        pattern = rf'(?P<anchor><a\b[^\n]*?)(><span class="nav-icon"(?: aria-hidden="true")?>)[^<]+</span>(<span[^>]*?data-site-edit-key="nav\.(?:heading\.)?{key}"[^>]*>)'
        def group(m):
            a = m['anchor'] if 'aria-labelledby' in m['anchor'] else m['anchor'] + f' aria-labelledby="{label}"'
            span = m[3] if ' id=' in m[3] else m[3][:-1] + f' id="{label}">'
            return a + '><span class="nav-icon" aria-hidden="true">' + module(menu_groups[key]) + '</span>' + span
        s = sub(pattern, group, s)

    pattern = r'(<a data-site-nav-id="([a-z-]+)"[^\n]+?)(><(?:i|span class="nav-icon")>)([^<]+)(</(?:i|span)>)(<span data-site-edit-key="nav\.[^"]+")'
    def main_link(m):
        label = f'hub-nav-label-{m[2]}'
        return m[1] + f' aria-labelledby="{label}"' + m[3][:-1] + ' aria-hidden="true">' + module(m[2]) + m[5] + m[6] + f' id="{label}"'
    s = sub(pattern, main_link, s, count=23)
    s = replace(s, '<span class="nav-icon"><?= e($customNavigationItem[\'icon\']) ?></span>', '<span class="nav-icon" aria-hidden="true"><?= e($customNavigationItem[\'icon\']) ?></span>')
    s = replace(s, '<span aria-hidden="true">←</span> Exit Admin Mode', svg('arrow-left') + ' Exit Admin Mode')
    s = replace(s, '<span aria-hidden="true">⚙</span> Admin Mode', module('admin-mode') + ' Admin Mode')
    s = replace(s, '<span aria-hidden="true">✎</span><span><strong>Edit site', '<span aria-hidden="true">' + svg('pencil-simple') + '</span><span><strong>Edit site')
    for css, name in [('topbar-action-icon', 'chats-circle'), ('topbar-action-icon topbar-bell-icon', 'bell')]:
        s = sub(r'<svg class="' + css + r'"[^>]*>[^\n]+?</svg>', lambda m: svg(name, css), s)
    s = sub(r"<i><\?= e\(match \(true\).*?\}\) \?></i>", lambda _: f"<i><?= {ns}::svg($notification['icon'] ?? 'bell') ?></i>", s)
    s = replace(s, '<div class="notification-empty"><span>✓</span>', '<div class="notification-empty"><span>' + svg('check-circle') + '</span>')
    s = replace(s, 'title="Delete notification">×</button>', 'title="Delete notification">' + svg('x') + '</button>')
    s = replace(s, 'View all notifications <span>→</span>', 'View all notifications <span>' + svg('arrow-right') + '</span>')
    s = replace(s, 'My account <span>›</span>', 'My account <span>' + svg('caret-right') + '</span>')
    s = replace(s, 'aria-label="Dismiss">×</button>', 'aria-label="Dismiss">' + svg('x') + '</button>')
    s = replace(s, '<body data-hub-mode=', f'<body data-hub-icon-sprite="<?= e({ns}::spriteUrl()) ?>" data-hub-mode=')
    save(p, s)

    p = 'views/navigation-custom-items.php'
    s = replace(read(p), "<i><?= e($customNavigationItem['icon']) ?></i>", "<i aria-hidden=\"true\"><?= e($customNavigationItem['icon']) ?></i>")
    save(p,s)

    p = 'views/observer-layout.php'
    s = require_view(read(p))
    s = replace(s, '<body data-appraisal-font=', f'<body data-hub-icon-sprite="<?= e({ns}::spriteUrl()) ?>" data-appraisal-font=')
    s = replace(s, '<span class="nav-icon">⌂</span>', '<span class="nav-icon" aria-hidden="true">' + module('observer') + '</span>')
    s = replace(s, '<span class="nav-icon">◇</span>', '<span class="nav-icon" aria-hidden="true">' + f'<?= {ns}::svg({ns}::observerName($key)) ?>' + '</span>')
    save(p,s)

    p = 'views/_hub-search-trigger.php'
    s = sub(r'<svg class="topbar-action-icon"[^>]*>[^\n]+?</svg>', lambda m: svg('magnifying-glass', 'topbar-action-icon'), read(p))
    save(p,s)

    p = 'views/dashboard.php'
    s = require_view(read(p))
    for old, name in [('▦', 'rota'), ('▤', 'notice-board')]:
        s = replace(s, f'<span class="dashboard-feature-icon" aria-hidden="true">{old}</span>', '<span class="dashboard-feature-icon" aria-hidden="true">' + module(name) + '</span>')
    s = replace(s, "<?= $notice['pinned'] ? '◆' : '▤' ?>", f"<?= $notice['pinned'] ? {ns}::svg('push-pin') : {ns}::module('notice-board') ?>")
    for old, name in [('▦','rota'),('✓','test-centre'),('◷','leave'),('⚙','admin-mode'),('☷','logs')]:
        s = sub(fr'(<span class="tool-glyph [a-z]+-tool">){old}(</span>)', lambda m: m[1] + module(name) + m[2], s)
    s = replace(s, 'Open →</b>', 'Open ' + svg('arrow-right') + '</b>', 3)
    s = replace(s, 'Enter →</b>', 'Enter ' + svg('arrow-right') + '</b>')
    save(p,s)
