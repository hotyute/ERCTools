from hashlib import sha256
from pathlib import Path
import re
import tarfile

root = Path.cwd()
release = root / 'runtime/hub-icon-picker-20261120'
files = (release / 'files.txt').read_text().splitlines()
with tarfile.open(release / 'release.tar') as archive:
    assert archive.getnames() == files
    assert all(archive.extractfile(path).read() == (root / path).read_bytes() for path in files)
old = (root / 'runtime/hub-icons-20261120/publish.template.sh').read_text()
draft = re.sub(r'declare -Ar new_refs=\(.*?\)\nreadonly -a files=\(.*?\)\n',
    "declare -Ar new_refs=(\n  [public/assets/icon-picker.css]=public/assets/app.css\n  [public/assets/icon-picker.js]=public/assets/site-editor.js\n)\n"
    + "readonly -a files=(\n" + "\n".join("  " + filename for filename in files) + "\n)\n", old, flags=re.S)
draft = draft.replace('patches/hub-icons-20261120-', 'patches/hub-icon-picker-20261120-').replace('}/.hub-icons-', '}/.hub-icon-picker-')
draft = draft.replace('Hub icon release stopped.', 'Icon picker release stopped.').replace('Hub icons published.', 'Icon picker published.')
hashes = [sha256((release / name).read_bytes()).hexdigest() for name in ['release.tar', 'base.sha256']]
draft = re.sub(r"('[a-f\d]{64}' release.tar) ('[a-f\d]{64}' base.sha256)", f"'{hashes[0]}' release.tar '{hashes[1]}' base.sha256", draft)
smoke = r"""(cd "$target"; /usr/bin/php <<'PHP'
<?php
declare(strict_types=1);
require 'src/Database.php';
require 'src/SiteEditorRepository.php';

$config = require '/etc/erc-hub/config.php';
$editor = new ERCHub\SiteEditorRepository((new ERCHub\Database($config['database']))->pdo());
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path = '/'): string { return $path; }
function hub_path(): string { return '/admin/site-settings'; }
function hub_asset_url(string $name): string
{
    $path = 'public/assets/' . $name;
    return '/assets/' . $name . '?v=' . (is_file($path) ? filemtime($path) . '-' . filesize($path) : '1');
}
function hub_avatar_style(array $user): string { return ''; }
function hub_initials(array $user): string { return 'QA'; }
function pickerPreview(ERCHub\SiteEditorRepository $editor, string $position): string
{
    $user = ['id' => 1, 'position' => $position, 'display_name' => 'Preview', 'username' => 'preview'];
    $siteEditorState = $editor->state($user);
    $activePage = $position === 'Administrator' ? 'admin-site-settings' : 'resources';
    $pageTitle = $position === 'Administrator' ? 'Site Settings' : 'Resources';
    $navigationModules = $editor->navigationModulesFor('resources', $user);
    $pageScripts = $position === 'Administrator' ? ['site-settings.js'] : [];
    ob_start();
    require $position === 'Administrator' ? 'views/site-settings.php' : 'views/resources.php';
    $content = ob_get_clean();
    ob_start();
    require 'views/layout.php';
    return ob_get_clean();
}

use ERCHub\HubIcon;
$settings = pickerPreview($editor, 'Administrator');
$siteScripts = [hub_asset_url('icon-picker.js'), hub_asset_url('site-settings.js')];
if (count(HubIcon::names()) < 100 || !HubIcon::has(HubIcon::DEFAULT_PICKER_ICON)
    || !str_contains($settings, 'data-hub-icon-catalogue')
    || !str_contains($settings, 'data-site-menu-icon')
    || !str_contains($settings, e(hub_asset_url('icon-picker.css')))
    || !str_contains($settings, e($siteScripts[0])) || !str_contains($settings, e($siteScripts[1]))
    || strpos($settings, e($siteScripts[0])) >= strpos($settings, e($siteScripts[1]))
    || str_contains(pickerPreview($editor, 'ERC'), 'data-hub-icon-catalogue')
    || !str_contains(HubIcon::custom(['icon_name' => 'book-open-text', 'icon' => '★']), 'data-hub-icon="book-open-text"')
    || HubIcon::custom(['icon' => '★']) !== '★') {
    throw new RuntimeException('The installed picker failed its catalogue, loading, permissions or rendering check.');
}
echo "Installed Site Settings picker, shared catalogue, save representation and restricted loading verified.\n";
PHP
)"""
draft = re.sub(r'\(cd "\$target"; /usr/bin/php <<\x27PHP\x27\n.*?^PHP\n\)', lambda _: smoke, draft, flags=re.S|re.M)
assert draft.count('@UPLOAD@') == 1 and 'hub-icons-20261120' not in draft
assert 'restricted loading verified' in draft
(release / 'publish.template.sh').write_bytes(draft.encode('utf-8'))
