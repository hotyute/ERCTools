from edit_core import *

def swap_spans(source, names):
    for old, icon in names.items():
        for tag in ('<span aria-hidden="true">', '<span>'):
            source = source.replace(tag + old + '</span>', tag + svg(icon) + '</span>')
    return source

# Replace the shared search symbol wherever it is rendered as a bare glyph.
for path in sorted((root / 'views').glob('*.php')):
    p = path.relative_to(root).as_posix()
    s = read(p)
    if '<span aria-hidden="true">⌕</span>' not in s and '<span>⌕</span>' not in s:
        continue
    if 'school-' in p:
        continue
    if view_require not in s:
        s = require_view(s)
    save(p, swap_spans(s, {'⌕':'magnifying-glass'}))

p = 'views/messages.php'
s = read(p)
s = sub(r'(?<=aria-controls="message-admin-dialog">)<svg[^\n]+?</svg>', lambda m: svg('shield-check'), s)
s = sub(r'(?<=aria-controls="message-selection-toolbar">)<svg[^\n]+?</svg>', lambda m: svg('check-square', 'message-group-avatar'), s)
s = sub(r'(?<=title="Group Details" hidden>)<svg[^\n]+?</svg>', lambda m: svg('users-three', 'message-group-avatar'), s)
s = sub(r'(<svg[^\n]*<path d="m20\.5 11\.5[^\n]+?</svg>)', lambda m: svg('paperclip'), s, count=2)
s = swap_spans(s, {'⊘':'prohibit', '⌫':'eraser', '→':'paper-plane-right', '×':'trash'})
for old, name in [
    ('message-action-plus','plus'), ('message-reply-draft-icon','arrow-bend-up-left'), ('message-edit-draft-icon','pencil-simple'),
]:
    s = re.sub(r'(<span class="' + old + r'" aria-hidden="true">)[^<]+</span>', lambda m: m[1] + svg(name) + '</span>', s)
save(p,s)

p = 'views/notice-board.php'
s = read(p)
if view_require not in s:
    s = require_view(s)
s = swap_spans(s, {'▤':'megaphone', '◆':'push-pin', '●':'clipboard-text', '✎':'pencil-simple',
    '☆':'star', '📎':'paperclip', '•≡':'list-bullets', '1≡':'list-numbers', '↗':'link', 'Tx':'eraser'})
s = replace(s, "<?= $isFavourite ? '★' : '☆' ?>", f"<?= {ns}::svg($isFavourite ? 'star-fill' : 'star') ?>", 2)
s = replace(s, '?>📎 Select files', '?>' + svg('paperclip') + ' Select files')
s = replace(s, '>' + svg('megaphone') + '</span><span title="<?= e($attachment', '>' + svg('file-text') + '</span><span title="<?= e($attachment')
for align, icon in [('Left','text-align-left'), ('Center','text-align-center'), ('Right','text-align-right')]:
    s = sub(r'(data-notice-format="justify' + align + r'"[^\n]+?>)<span aria-hidden="true">≡</span>', lambda m: m[1] + svg(icon), s)
save(p,s)

p = 'public/assets/notice-board.js'
s = read(p)
s = replace(s, "if (icon) icon.textContent = favouritesOnly ? '★' : '☆';",
              "icon?.replaceChildren(hub.icon(favouritesOnly ? 'star-fill' : 'star'));")
s = replace(s, "control.textContent = saved ? '★' : '☆';", "control.replaceChildren(hub.icon(saved ? 'star-fill' : 'star'));")
s = replace(s, """      name.textContent = `${attachment.kind === 'audio' ? '♫' : attachment.kind === 'video' ? '▶' : attachment.kind === 'photo' ? '▧' : '▤'} ${attachment.name}`;""",
    """      const attachmentIcon = { audio: 'music-notes', video: 'film-strip', photo: 'image' };
      name.append(hub.icon(attachmentIcon[attachment.kind] || 'file-text'), ` ${attachment.name}`);""")
s = replace(s, """      name.textContent = `${entry.file.type.startsWith('audio/') ? '♫' : entry.file.type.startsWith('video/') ? '▶' : entry.file.type.startsWith('image/') ? '▧' : '▤'} ${entry.file.name}`;""",
    """      const attachmentIcon = { audio: 'music-notes', video: 'film-strip', image: 'image' };
      name.append(hub.icon(attachmentIcon[entry.file.type.split('/')[0]] || 'file-text'), ` ${entry.file.name}`);""")
save(p,s)

p = 'views/rota.php'
s = swap_spans(read(p), {'▦':'calendar-dots', '⧉':'copy', '▣':'clipboard', '↶':'arrow-counter-clockwise', '↷':'arrow-clockwise'})
s = replace(s, '<span class="fit-month-icon" aria-hidden="true">31</span>', svg('arrows-out-line-horizontal', 'fit-month-layout-icon'))
s = replace(s, '<span class="fullscreen-icon" aria-hidden="true">⛶</span>', '<span class="fullscreen-icon" aria-hidden="true">' + svg('corners-out') + '</span>')
s = replace(s, 'aria-label="More rota options">•••</button>', 'aria-label="More rota options">' + svg('dots-three') + '</button>')
s = replace(s, '<span class="day-note-range-icon" aria-hidden="true">↔</span>', '<span class="day-note-range-icon" aria-hidden="true">' + svg('arrows-left-right') + '</span>')
save(p,s)

p = 'public/assets/rota.js'
s = replace(read(p), "if (ui.fullscreenIcon) ui.fullscreenIcon.textContent = active ? '↙' : '⛶';",
              "ui.fullscreenIcon?.replaceChildren(hub.icon(active ? 'corners-in' : 'corners-out'));")
s = replace(s, "const shiftTypes = create('button', '', '▦  Manage Rota Key');",
              "const shiftTypes = create('button', '');\n      shiftTypes.append(hub.icon('calendar-dots'), ' Manage Rota Key');")
save(p,s)

p = 'views/admin.php'
s = read(p)
for old, icon in [('◷','clock-countdown'),('…','hourglass'),('✓','calendar-check'),('—','calendar-x')]:
    s = replace(s, f"'icon' => {old!r}", f"'icon' => {icon!r}")
s = replace(s, "<?= e($leaveGroup['icon']) ?>", f"<?= {ns}::svg($leaveGroup['icon']) ?>")
s = replace(s, '<span class="question-category-manager-icon" aria-hidden="true">⌘</span>',
              '<span class="question-category-manager-icon" aria-hidden="true">' + svg('tag') + '</span>')
save(p,s)

for path, old, rendered in [
    ('admin-reminders', '<span class="reminders-rota-source-icon" aria-hidden="true">▦</span>',
     '<span class="reminders-rota-source-icon" aria-hidden="true">' + svg('calendar-dots') + '</span>'),
    ('personal-files', '<span class="pf-folder-drawing" aria-hidden="true">▱</span>',
     '<span class="pf-folder-drawing" aria-hidden="true">' + svg('folder-lock') + '</span>'),
    ('sentryp-trip-data', '<span aria-hidden="true">▤</span>', svg('suitcase-rolling')),
    ('_attachment-storage', '<span aria-hidden="true">📎</span>', '<span aria-hidden="true">' + svg('paperclip') + '</span>'),
    ('brew-fund', '<span class="brew-steward-mark" aria-hidden="true">£</span>',
     '<span class="brew-steward-mark" aria-hidden="true">' + svg('coffee') + '</span>'),
    ('appraisals', '<span>★</span>', '<span>' + svg('chart-line-up') + '</span>'),
    ('_sign-out-options', None, None),
]:
    p = f'views/{path}.php'; s = read(p)
    if view_require not in s and not path.startswith('_sign-out'):
        s = require_view(s)
    if path == '_sign-out-options':
        s = sub(r'<svg class="sign-out-power"[^\n]+?</svg>', lambda m: svg('power', 'sign-out-power'), s)
    else:
        s = replace(s, old, rendered)
    save(p,s)

p = 'public/assets/app.css'
s = read(p)
s = replace(s, '.topbar-action-icon,.topbar-bell-icon {', '.topbar-action-icon.hub-icon,.topbar-bell-icon.hub-icon {')
s += """
.fit-month-layout-icon { font-size: 18px; }
.rota-fullscreen-button .fullscreen-icon > .hub-icon { font-size: 16px; }
.message-thread-action .hub-icon { width: 16px; height: 16px; }
.message-admin-button > .hub-icon { display: block; }
.compact-stat-filter-icon.hub-icon { fill: currentColor; }
"""
save(p,s)
p = 'public/assets/admin-mode.css'
s = replace(read(p), '.admin-mode-mobile > :is(a, button) > span:first-child { font-size: 15px; }',
              '.admin-mode-mobile > :is(a, button) > .hub-icon { font-size: 17px; }')
save(p,s)
