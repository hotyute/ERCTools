from edit_core import *

p = 'views/layout.php'
s = read(p)
s = sub(r'(data-site-edit-key="nav\.[^"]+") (id="hub-nav-label-[a-z-]+")', r'\2 \1', s, count=27)
save(p,s)

p = 'views/_compact-stats.php'
s = require_view(read(p))
s = replace(s, "$statHasIcon = !empty($statCard['icon']);", "$statHasIcon = !empty($statCard['icon_name']) || !empty($statCard['icon']);")
s = replace(s, "<?= $statEscape($statCard['icon']) ?>", f"<?= isset($statCard['icon_name']) ? {ns}::svg($statCard['icon_name']) : $statEscape($statCard['icon']) ?>")
s = sub(r'<svg class="compact-stat-filter-icon"[^\n]+?</svg>', lambda _:svg('funnel', 'compact-stat-filter-icon'), s)
save(p,s)

stat_modules = {
    'account-creator': {'◎':'users-three', '✓':'user-check', '–':'user-minus', 'A':'shield-star'},
    'call-log': {'☎':'phone-incoming', '↗':'arrow-bend-up-right', '!':'alarm', '✓':'check-circle'},
    'it-faults': {'🖥':'desktop-tower', '○':'tray', '⌁':'magnifying-glass', '✓':'check-circle'},
    'development-tracker': {'☷':'kanban', '＋':'plus-circle', '↗':'arrow-circle-right', '◎':'clipboard-text', '✓':'check-circle'},
}
for name, marks in stat_modules.items():
    p = f'views/{name}.php'; s = read(p)
    for mark, icon in marks.items():
        pattern = r"(\$?[^\n]*?\bforeach \([^\n]*?)(" + re.escape(repr(mark)) + r")"
        s = sub(pattern, lambda m: m[1] + repr(icon), s)
    s = replace(s, "'icon' => $statIcon" if name != 'development-tracker' else "'icon' => $icon",
                  "'icon_name' => $statIcon" if name != 'development-tracker' else "'icon_name' => $icon")
    save(p,s)

for name, marks in {
    'brew-fund': {'£':'coins', '↗':'hand-coins', '↘':'shopping-cart', '≠':'scales'},
    'tests': {'!':'clipboard-text', '✓':'check-circle', '◷':'timer'},
    'leave': {'↓':'arrow-circle-down', '↑':'arrow-circle-up'},
}.items():
    p = f'views/{name}.php'; s = read(p)
    for mark, icon in marks.items():
        s = replace(s, f"'icon' => {mark!r}", f"'icon_name' => {icon!r}")
    save(p,s)

p = 'views/event-calendar.php'
s = require_view(sub(r'^<\?php \$eventIcon[^\n]+\n', '', read(p)))
s = sub(r'<svg class="event-icon-library"[^\n]+\n.*?</defs></svg>\n', '', s, flags=re.S)
names = {'calendar':'calendar-star', 'layout':'layout', 'download':'download-simple', 'print':'printer',
         'categories':'tag', 'plus':'plus', 'search':'magnifying-glass','repeat':'repeat','check':'check','link':'link'}
s = sub(r"<\?= \$eventIcon\('([^']+)'\) \?>", lambda m: svg(names[m[1]], 'event-icon'),
        s, count=len(re.findall(r"<\?= \$eventIcon", s)))
save(p,s)

p = 'public/assets/event-calendar.js'
s = sub(r'  const icon = name => [^\n]+', "  const icon = name => hub.icon(name, 'event-icon').outerHTML;", read(p))
s = replace(s, "icon('calendar')", "icon('calendar-star')")
save(p,s)

p = 'public/assets/event-calendar.css'
s = sub(r'^\.event-icon-library[^\n]+\n', '', read(p))
s = replace(s, 'fill:none; stroke:currentColor; stroke-width:1.7; stroke-linecap:round; stroke-linejoin:round; ', '')
s = replace(s, 'color:#7fa69d; stroke-width:1.2;', 'color:#7fa69d;')
save(p,s)

p = 'views/development-tracker.php'
s = require_view(read(p))
s = sub(r'  <svg class="dev-symbols"[^\n]+\n.*?</defs></svg>\n', '', s, flags=re.S)
s = sub(r'<svg class="dev-icon" aria-hidden="true"><use href="#dev-icon-tweak"/></svg>', lambda m: svg('sliders-horizontal', 'dev-icon'), s)
s = sub(r'<svg class="dev-icon" viewBox="0 0 24 24"[^\n]+?</svg>', lambda m: svg('caret-down', 'dev-icon'), s)
s = replace(s, '<span aria-hidden="true">⌕</span>', svg('magnifying-glass', 'dev-icon'))
s = replace(s, '<span aria-hidden="true">＋</span>', svg('plus'))
save(p,s)

p = 'public/assets/development-tracker.js'
s = sub(r'  const icon = name => [^\n]+', """  const kindIcons = { bug: 'bug-beetle', tweak: 'sliders-horizontal', fix: 'wrench', feature: 'sparkle' };
  const icon = name => hub.icon(name, 'dev-icon').outerHTML;""", read(p))
s = replace(s, 'icon(entry.kind)', "icon(kindIcons[entry.kind] || 'kanban')")
s = replace(s, 'icon(e.kind)', "icon(kindIcons[e.kind] || 'kanban')")
s = replace(s, "icon('comment')", "icon('chat-text')")
s = replace(s, "icon('arrow')", "icon('arrow-right')")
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
