from edit_core import *

p = 'public/assets/development-tracker.js'
s = sub(r'  const icon = name => [^\n]+', """  const kindIcons = { bug: 'bug-beetle', tweak: 'sliders-horizontal', fix: 'wrench', feature: 'sparkle' };
  const icon = name => hub.icon(name, 'dev-icon').outerHTML;""", read(p))
s = replace(s, 'icon(entry.kind)', "icon(kindIcons[entry.kind] || 'kanban')")
s = replace(s, 'icon(e.kind)', "icon(kindIcons[e.kind] || 'kanban')")
s = replace(s, "completed ? 'arrow' : 'check'", "completed ? 'arrow-right' : 'check'")
save(p,s)

p = 'public/assets/development-tracker.css'
s = sub(r'^\.dev-symbols \{[^}]+\}\n', '', read(p), flags=re.M)
s = replace(s, '  fill:none;\n  stroke:currentColor;\n  stroke-width:1.7;\n  stroke-linecap:round;\n  stroke-linejoin:round;\n', '')
save(p,s)

for name in ['training','sops']:
    p = f'views/{name}.php'; s = require_view(read(p))
    s = sub(r'<svg viewBox="0 0 24 24"[^\n]+?<circle[^\n]+?</svg>', lambda m: svg('magnifying-glass'), s)
    if name == 'sops':
        s = sub(r'^\$topicIcons = \[.*?^\];', """$topicIcons = [
    'operations' => 'flow-arrow',
    'systems' => 'monitor',
    'setup' => 'sliders-horizontal',
];""", s, flags=re.M|re.S)
        s = sub(r'<svg viewBox="0 0 24 24"[^\n]+?<path d="<\?= e\(\$topicIcons\[\$category\]\) \?>"[^\n]+?</svg>',
                lambda m: f"<?= {ns}::svg($topicIcons[$category]) ?>", s)
        s = sub(r'<svg viewBox="0 0 24 24"[^\n]+?<rect x="3" y="5"[^\n]+?</svg>', lambda m: svg('presentation-chart'), s)
        s = replace(s, '<span aria-hidden="true">↗</span>', svg('arrow-up-right'), 2)
        s = replace(s, '<span aria-hidden="true">‹</span>', svg('caret-left'))
        s = replace(s, '<span aria-hidden="true">›</span>', svg('caret-right'))
    else:
        s = replace(s, '<span aria-hidden="true">→</span>', svg('arrow-right'))
    save(p,s)

p = 'views/site-settings.php'
s = require_view(read(p))
icons = iter(['text-aa', 'list-bullets', 'clock', 'calendar-dots', 'calendar-star', 'megaphone', 'chats-circle', 'coins'])
s = sub(r'(<span class="site-settings-icon"(?: aria-hidden="true")?>)[^<]+(</span>)',
        lambda m: m[1] + svg(next(icons)) + m[2], s, count=8)
save(p,s)

p = 'views/observer.php'
s = require_view(read(p))
s = replace(s, "<small><?= e($module['group']) ?></small>",
    f"<small><?= {ns}::svg({ns}::observerName($key)) ?> <?= e($module['group']) ?></small>")
s = replace(s, '<b aria-hidden="true">→</b>', svg('arrow-right'))
save(p,s)

p = 'views/_hub-search.php'
s = replace(read(p), '<span data-command-loader aria-hidden="true">⌕</span>', '<span data-command-loader aria-hidden="true">' + svg('magnifying-glass') + '</span>')
save(p,s)
