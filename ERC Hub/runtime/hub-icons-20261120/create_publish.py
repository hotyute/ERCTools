from pathlib import Path
from hashlib import sha256
import re

root = Path.cwd()
package = root / 'runtime/hub-icons-20261120'
files = (package / 'files.txt').read_text().splitlines()
draft = (root / 'runtime/admin-mode-20261120/publish.template.sh').read_text()
draft = re.sub(r'declare -Ar new_refs=\(.*?\)\nreadonly -a files=\(.*?\)\n',
    "declare -Ar new_refs=(\n  [public/assets/hub-icons.svg]=public/assets/app.css\n  [src/HubIcon.php]=src/SiteEditorRepository.php\n)\n"
    + "readonly -a files=(\n" + "\n".join("  " + filename for filename in files) + "\n)\n",
    draft, flags=re.S)
draft = draft.replace('/patches/admin-mode-20261120-', '/patches/hub-icons-20261120-').replace('}/.admin-mode-', '}/.hub-icons-')
draft = draft.replace('Admin Mode release stopped.', 'Hub icon release stopped.').replace('Admin Mode published.', 'Hub icons published.')
hashes = [sha256((package / name).read_bytes()).hexdigest() for name in ['release.tar', 'base.sha256']]
draft = re.sub(r"('[a-f\d]{64}' release.tar) ('[a-f\d]{64}' base.sha256)", f"'{hashes[0]}' release.tar '{hashes[1]}' base.sha256", draft)
code = r"""(cd "$target"; /usr/bin/php <<'PHP'
<?php
declare(strict_types=1);
require 'src/Database.php';
require 'src/SiteEditorRepository.php';

$config = require '/etc/erc-hub/config.php';
$editor = new ERCHub\SiteEditorRepository((new ERCHub\Database($config['database']))->pdo());
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path = '/'): string { return $path; }
function hub_path(): string { return '/resources'; }
function hub_asset_url(string $name): string
{
    $path = 'public/assets/' . $name;
    return '/assets/' . $name . '?v=' . (is_file($path) ? filemtime($path) . '-' . filesize($path) : '1');
}
function hub_avatar_style(array $user): string { return ''; }
function hub_initials(array $user): string { return 'QA'; }
$user = ['id' => 1, 'position' => 'Administrator', 'display_name' => 'Preview', 'username' => 'preview']
    + array_fill_keys(['can_manage_portal', 'can_manage_permissions', 'can_manage_employee_shifts',
        'can_manage_tests', 'can_manage_training', 'can_view_personal_files', 'can_review_leave', 'can_manage_leave_balances'], true);
$siteEditorState = $editor->state($user);
$sprite = file_get_contents('public/assets/hub-icons.svg');
foreach (['resources' => 'Resources', 'admin-overview' => 'Admin Overview'] as $view => $pageTitle) {
    $activePage = $view;
    $navigationModules = $editor->navigationModulesFor('resources', $user);
    $adminSections = $editor->adminSectionsFor($user);
    ob_start();
    require 'views/' . $view . '.php';
    $content = ob_get_clean();
    ob_start();
    require 'views/layout.php';
    $markup = ob_get_clean();
    if (!str_contains($markup, 'data-hub-icon-sprite="' . e(hub_asset_url('hub-icons.svg')) . '"')
        || !str_contains($markup, 'data-hub-icon="magnifying-glass"')
        || ($view === 'admin-overview' && !str_contains($content, 'data-hub-icon="bell-ringing"'))) {
        throw new RuntimeException('Expected icon markup missing from ' . $pageTitle);
    }
    preg_match_all('/data-hub-icon="([a-z][a-z0-9-]*)"/', $markup, $matches);
    foreach (array_unique($matches[1]) as $symbol) {
        if (!str_contains($sprite, '<symbol id="' . $symbol . '"')) {
            throw new RuntimeException('Missing sprite symbol in installed ' . $pageTitle . ' view: ' . $symbol);
        }
    }
}
echo "Installed Resources and Admin Mode rendered with valid icon references.\n";
PHP
)"""
draft = re.sub(r'\(cd "\$target"; /usr/bin/php <<\x27PHP\x27\n.*?^PHP\n\)', lambda _: code, draft, flags=re.S|re.M)
assert 'admin-mode-20261120' not in draft and draft.count('@UPLOAD@') == 1
assert 'valid icon references' in draft
(package / 'publish.template.sh').write_bytes(draft.encode('utf-8'))
