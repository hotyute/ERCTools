#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-admin-mode-20261120-VFOJWuIiqH'
readonly target=/var/www/erc
declare -Ar new_refs=(
  [views/_admin-navigation.php]=views/navigation-custom-items.php
  [views/admin-overview.php]=views/sentryp.php
  [public/assets/admin-mode.css]=public/assets/app.css
)
readonly -a files=(views/_admin-navigation.php views/admin-overview.php public/assets/admin-mode.css
  src/SiteEditorRepository.php views/layout.php views/site-settings.php views/admin.php views/dashboard.php
  public/index.php public/assets/app.js public/assets/site-editor.js public/assets/admin.js)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/admin-mode-20261120-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
(cd "$backup"; printf '%s  %s\n' 'a04c46b54e229e2da7173db9861f192866e1dfc14af623a3ee7bdfdffaf88572' release.tar 'be91ff1105f07a2d900a19601a41acd30855df065ca2e5617f1a76dd32e73d95' base.sha256 | sha256sum -c --strict -)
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
      restore=$(mktemp "$target/${file%/*}/.admin-mode-restore-XXXXXX") &&
        cp -a "$backup/original/$file" "$restore" &&
        mv -T "$restore" "$target/$file" || restore_failed=1
    fi
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Admin Mode release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.admin-mode-XXXXXX")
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
function hub_path(): string { return '/admin'; }
function hub_asset_url(string $name): string { return '/assets/' . $name; }
function hub_avatar_style(array $user): string { return ''; }
function hub_initials(array $user): string { return 'SM'; }
$user = ['id' => 1, 'position' => 'Administrator', 'display_name' => 'Preview', 'username' => 'preview',
    'can_manage_portal' => true, 'can_manage_permissions' => true, 'can_manage_employee_shifts' => true];
$siteEditorState = $editor->state($user);
if (in_array('admin', $siteEditorState['navigation']['main'], true)
    || array_diff(['admin-powers', 'admin-shifts'], $siteEditorState['navigation']['admin']) !== []) {
    throw new RuntimeException('The installed Admin Mode did not migrate the previous menu.');
}
$delegated = ['position' => 'ERC', 'can_manage_portal' => true, 'can_view_personal_files' => true];
$visible = array_filter(ERCHub\SiteEditorRepository::adminNavigationItems($delegated), static fn ($item) => $item['kind'] === 'link');
if (array_keys($visible) !== ['admin-p-files'] || ERCHub\SiteEditorRepository::canUseAdminMode(['position' => 'ERC'])) {
    throw new RuntimeException('Admin Mode rendering broadened access.');
}
$activePage = 'admin-overview';
$pageTitle = 'Admin Overview';
$adminSections = $editor->adminSectionsFor($user);
ob_start();
require 'views/admin-overview.php';
$content = ob_get_clean();
ob_start();
require 'views/layout.php';
$markup = ob_get_clean();
if (!str_contains($markup, 'data-hub-mode="admin"') || !str_contains($markup, 'data-exit-admin-mode')
    || !str_contains($markup, 'admin-mode.css') || !str_contains($markup, 'data-site-module-id="admin-reminders"')) {
    throw new RuntimeException('The installed Admin overview did not render.');
}
echo "Installed Admin overview, saved navigation and delegated access verified.\n";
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
printf '\nAdmin Mode published. Backup: %s\n' "$backup"
