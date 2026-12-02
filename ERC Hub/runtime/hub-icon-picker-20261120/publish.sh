#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-hub-icon-picker-20261120-vDcGKEYTxd'
readonly target=/var/www/erc
declare -Ar new_refs=(
  [public/assets/icon-picker.css]=public/assets/app.css
  [public/assets/icon-picker.js]=public/assets/site-editor.js
)
readonly -a files=(
  public/assets/icon-picker.css
  public/assets/icon-picker.js
  src/HubIcon.php
  src/SiteEditorRepository.php
  views/layout.php
  views/site-settings.php
  views/navigation-custom-items.php
  views/navigation-modules.php
  views/admin-overview.php
  public/assets/site-editor.js
  public/assets/site-settings.js
  public/assets/app.css
)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/hub-icon-picker-20261120-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
(cd "$backup"; printf '%s  %s\n' 'fba9127228bb04baffcdb8d43bf861d42167e9164201424e9725d62bff257eb2' release.tar '3850fcc8562d09f42be1a99fcf7eb94b853f5645df8c30e17e96a24c5f3dddc9' base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  [[ $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if [[ -v "new_refs[$file]" ]]; then
    [[ ! -e "$target/$file" && ! -L "$target/$file" ]]
  else
    [[ -f "$target/$file" && ! -L "$target/$file" ]]
  fi
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    if [[ -v "new_refs[$file]" ]]; then
      rm -f -- "$target/$file" || restore_failed=1
    else
      restore=$(mktemp "$target/${file%/*}/.hub-icon-picker-restore-XXXXXX") &&
        cp -a "$backup/original/$file" "$restore" &&
        mv -T "$restore" "$target/$file" || restore_failed=1
    fi
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Icon picker release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.hub-icon-picker-XXXXXX")
  if [[ -v "new_refs[$file]" ]]; then
    cp -a "$target/${new_refs[$file]}" "${staged[$index]}"
  else
    install -d -m 0700 "$backup/original/${file%/*}"
    cp -a "$target/$file" "$backup/original/$file"
    cp -a "$target/$file" "${staged[$index]}"
  fi
  cat "$release/$file" > "${staged[$index]}"
done
for index in "${!files[@]}"; do
  replaced+=("${files[$index]}")
  mv -T "${staged[$index]}" "$target/${files[$index]}"
done
systemctl reload php8.5-fpm.service
(cd "$target"; /usr/bin/php <<'PHP'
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
)
for file in "${files[@]}"; do
  cmp "$target/$file" "$release/$file"
  if [[ "$file" == public/assets/* ]]; then
    asset="${file##*/}"
    version=$(stat -c '%Y-%s' "$target/$file")
    origin "assets/$asset?v=$version" > "$backup/served-$asset"
    cmp "$backup/served-$asset" "$release/$file"
  fi
done
origin health
trap - ERR
printf '\nIcon picker published. Backup: %s\n' "$backup"
