from edit_core import *

def read(path):
    source = base / path
    return (source if source.exists() else root / path).read_bytes().decode('utf-8').replace('\r\n', '\n')

p = 'src/HubSearchRepository.php'
s = read(p)
s = replace(s, r'namespace ERCHub;', "namespace ERCHub;\n\nrequire_once __DIR__ . '/HubIcon.php';")
s = replace(s, "'glyph' => $source['glyph']", "'icon' => $source['icon']")
sources = {
    'notices': 'notice-board', 'notice_replies': '#arrow-bend-up-left', 'messages': 'messages', 'reports': 'school-reports',
    'calls': 'call-log', 'it_faults': 'it-faults', 'reading': 'training', 'tests': 'test-centre', 'countries': 'countries',
    'sentryp_tracker': 'sentryp-tracker', 'sentryp_trip_data': 'sentryp-trip-data', 'event_calendar': 'event-calendar',
    'templates': 'wording-templates', 'brew_fund': 'brew-fund', 'threat_levels': 'threat-level-log', 'people': 'team',
    'appraisals': 'appraisals', 'leave': 'leave', 'hours': 'hours-tracker', 'rota_shifts': 'rota', 'rota_days': 'rota',
    'rota_notes': '#note-pencil', 'rota_cell_notes': '#note-pencil', 'rota_private_notes': '#lock-key',
    'reading_catalogue': 'training', 'test_library': 'test-centre', 'questions': 'admin-questions',
    'reminders': 'admin-reminders', 'hours_audit': 'hours-tracker', 'development_tracker': 'development-tracker',
}
for key, name in sources.items():
    icon = repr(name[1:]) if name.startswith('#') else f'HubIcon::moduleName({name!r})'
    pattern = r"(?:'" + key + r"'\s*=>|\$sources\['" + key + r"'\]\s*=)\s*\[(?:(?!'glyph'|;).)*?'glyph'\s*=>\s*'[^']*'"
    s = sub(pattern, lambda m: m[0][:m[0].index("'glyph'")] + "'icon' => " + icon, s, flags=re.S)
assert "'glyph'" not in s
save(p,s)

p = 'src/NotificationRepository.php'
s = read(p)
s = replace(s, "require_once __DIR__ . '/PermissionRepository.php';", "require_once __DIR__ . '/PermissionRepository.php';\nrequire_once __DIR__ . '/HubIcon.php';")
s = replace(s, "                $items[] = $item;", """                $item['icon'] = match ($item['type']) {
                    'custom_reminder' => HubIcon::moduleName('admin-reminders'),
                    'daily_task_discrepancy' => 'flag',
                    default => HubIcon::moduleName($this->moduleForNotification((string) $item['type'], $item['link_url']) ?? '', 'bell'),
                };
                $items[] = $item;""")
save(p,s)

p = 'views/notifications.php'
s = require_view(read(p))
s = sub(r"<i><\?= e\(match \(true\).*?\}\) \?></i>", lambda _: f"<i><?= {ns}::svg($notification['icon'] ?? 'bell') ?></i>", s)
s = replace(s, '<div class="empty-state test-empty"><span>✓</span>', '<div class="empty-state test-empty"><span>' + svg('check-circle') + '</span>')
s = replace(s, 'title="Delete notification">×</button>', 'title="Delete notification">' + svg('x') + '</button>')
s = replace(s, '<em>→</em>', '<em>' + svg('arrow-right') + '</em>')
save(p,s)

p = 'public/assets/app.js'
s = read(p)
start = '  function endSession(reason'
s = s.replace(start, """  const iconSprite = body.dataset.hubIconSprite || url('/assets/hub-icons.svg');

  function icon(name, className = '') {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const symbol = /^[a-z][a-z0-9-]*$/.test(String(name ?? '')) ? name : 'circle';
    svg.setAttribute('class', ('hub-icon ' + className).trim());
    svg.setAttribute('data-hub-icon', symbol);
    svg.setAttribute('viewBox', '0 0 256 256');
    svg.setAttribute('width', '1em');
    svg.setAttribute('height', '1em');
    svg.setAttribute('fill', 'currentColor');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    const use = document.createElementNS(svg.namespaceURI, 'use');
    use.setAttribute('href', iconSprite + '#' + symbol);
    svg.append(use);
    return svg;
  }

""" + start, 1)
s = sub(r'  const notificationIcon = \(type\) => \{[^}]+\};\n', '', s)
s = replace(s, "const icon = document.createElement('span'); icon.textContent = '✓';", "const mark = document.createElement('span'); mark.append(icon('check-circle'));")
s = replace(s, 'empty.append(icon, strong, small);', 'empty.append(mark, strong, small);')
s = replace(s, "const icon = document.createElement('i'); icon.textContent = notificationIcon(item.type || '');",
              "const mark = document.createElement('i'); mark.append(icon(item.icon || 'bell'));", 2)
s = replace(s, "link.append(icon, copy);", "link.append(mark, copy);", 2)
s = replace(s, "remove.textContent = '×';", "remove.append(icon('x'));", 2)
s = replace(s, "item.link_url, item.type]", "item.link_url, item.icon]")
s = replace(s, "empty.innerHTML = '<span>✓</span><strong>You’re all caught up</strong><p>New activity will appear here.</p>';", 'empty.innerHTML = `<span>${icon(\'check-circle\').outerHTML}</span><strong>You’re all caught up</strong><p>New activity will appear here.</p>`;', 2)
s = replace(s, "const arrow = document.createElement('em'); arrow.textContent = '→';", "const arrow = document.createElement('em'); arrow.append(icon('arrow-right'));")
s = replace(s, "    link.append(commandElement('span', 'command-glyph', item.glyph || '⌕'), copy);",
    """    const mark = commandElement('span', 'command-glyph');
    mark.setAttribute('aria-hidden', 'true');
    if (item.customIcon) mark.textContent = item.customIcon;
    else mark.append(icon(item.icon || 'magnifying-glass'));
    link.append(mark, copy);""")
s = replace(s, """      const glyph = anchor.querySelector('.nav-icon, i')?.textContent.trim() || '◇';
      const link = commandLink({ title: label, excerpt: 'Open this section', url: anchor.href, glyph,""",
    """      const iconName = anchor.querySelector('[data-hub-icon]')?.dataset.hubIcon;
      const customIcon = anchor.matches('[data-site-nav-custom]') ? anchor.querySelector('.nav-icon, i')?.textContent.trim() : '';
      const link = commandLink({ title: label, excerpt: 'Open this section', url: anchor.href, icon: iconName, customIcon,""")
s = replace(s, '  window.ERCHub = {\n    api,', '  window.ERCHub = {\n    api,\n    icon,')
save(p,s)

p = 'public/assets/daily-tasks.js'
s = replace(read(p), """      const icon = node('span', '', '⚑');
      icon.setAttribute('aria-hidden', 'true');
      flag.append(icon);""", """      flag.append(hub.icon('flag'));""")
save(p,s)

p = 'public/assets/daily-tasks.css'
s = replace(read(p), '[data-daily-action="flag-discrepancy"] > span', '[data-daily-action="flag-discrepancy"] > .hub-icon')
save(p,s)

p = 'public/assets/admin-mode.css'
s = read(p)
s = replace(s, '.admin-mode-section a > .ui-chevron { color: #9d744d; transform: rotate(-45deg); }', '.admin-mode-section-arrow { color: #9d744d; font-size: 11px; }')
save(p,s)

p = 'public/assets/app.css'
s = read(p)
s += """
/* Designer-drawn workspace symbols. Colour inherits from the control or tile. */
.hub-icon { display: inline-block; flex: none; vertical-align: -.13em; }
.nav-icon > .hub-icon, .main-nav a > i > .hub-icon, .nav-menu-submenu a > i > .hub-icon { display: block; margin-inline: auto; }
.nav-menu-submenu > a > i > .hub-icon { font-size: calc(1em + 4px); }
.large-tool-icon > .hub-icon { font-size: 27px; }
.admin-mode-section-icon > .hub-icon { font-size: 21px; }
.command-glyph > .hub-icon, .notification-mini-item > a > i > .hub-icon, .notification-page-item > a > i > .hub-icon { font-size: 20px; }
.navigation-module-card > div > .hub-icon { font-size: 16px; }
.dashboard-feature-icon > .hub-icon, .tool-glyph > .hub-icon { font-size: 1.15em; }

.navigation-module-card:is([data-site-module-id="rota"],[data-site-module-id="sentryp-tracker"],[data-site-module-id="hours-tracker"]) .large-tool-icon { color: #254f88; background: #e6effa; }
.navigation-module-card:is([data-site-module-id="notice-board"],[data-site-module-id="call-log"],[data-site-module-id="brew-fund"]) .large-tool-icon { color: #8b4919; background: #f9ecdc; }
.navigation-module-card:is([data-site-module-id="messages"],[data-site-module-id="event-calendar"],[data-site-module-id="wording-templates"]) .large-tool-icon { color: #614a8c; background: #eee8f7; }
.navigation-module-card:is([data-site-module-id="appraisals"],[data-site-module-id="sentryp-trip-data"]) .large-tool-icon { color: #8b3f62; background: #f7e8ef; }
.navigation-module-card:is([data-site-module-id="it-faults"],[data-site-module-id="threat-level-log"]) .large-tool-icon { color: #8b423c; background: #f9eae6; }
"""
save(p,s)
