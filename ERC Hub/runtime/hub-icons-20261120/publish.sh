#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-hub-icons-20261120-9Nk5UX2V45'
readonly target=/var/www/erc
declare -Ar new_refs=(
  [public/assets/hub-icons.svg]=public/assets/app.css
  [src/HubIcon.php]=src/SiteEditorRepository.php
)
readonly -a files=(
  public/assets/hub-icons.svg
  src/HubIcon.php
  public/assets/admin-mode.css
  public/assets/app.css
  public/assets/app.js
  public/assets/daily-tasks.css
  public/assets/daily-tasks.js
  public/assets/development-tracker.css
  public/assets/development-tracker.js
  public/assets/event-calendar.css
  public/assets/event-calendar.js
  public/assets/notice-board.js
  public/assets/rota.js
  src/HubSearchRepository.php
  src/NotificationRepository.php
  src/SiteEditorRepository.php
  views/_admin-navigation.php
  views/_attachment-storage.php
  views/_compact-stats.php
  views/_hub-search-trigger.php
  views/_hub-search.php
  views/_sign-out-options.php
  views/account-creator.php
  views/admin-employee-shifts.php
  views/admin-overview.php
  views/admin-reminders.php
  views/admin-rota-lab.php
  views/admin.php
  views/appraisals.php
  views/brew-fund.php
  views/call-log.php
  views/dashboard.php
  views/development-tracker.php
  views/event-calendar.php
  views/it-faults.php
  views/layout.php
  views/leave.php
  views/logs.php
  views/messages.php
  views/navigation-custom-items.php
  views/navigation-modules.php
  views/notice-board.php
  views/notifications.php
  views/observer-layout.php
  views/observer.php
  views/personal-files.php
  views/resources.php
  views/rota.php
  views/sentryp-tracker.php
  views/sentryp-trip-data.php
  views/sentryp.php
  views/site-settings.php
  views/sops.php
  views/team.php
  views/templates.php
  views/tests.php
  views/tools.php
  views/training-menu.php
  views/training.php
)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/hub-icons-20261120-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
(cd "$backup"; printf '%s  %s\n' '7e7b86e9c7486aa07979f05d39b6d5d8d7905d881d4c689ab00bbe8b0c01ef99' release.tar '0fd3ef567de9ac3be86304781aa4d4c43abf9edc69865a72740c3b163377b33e' base.sha256 | sha256sum -c --strict -)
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
      restore=$(mktemp "$target/${file%/*}/.hub-icons-restore-XXXXXX") &&
        cp -a "$backup/original/$file" "$restore" &&
        mv -T "$restore" "$target/$file" || restore_failed=1
    fi
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Hub icon release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.hub-icons-XXXXXX")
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
printf '\nHub icons published. Backup: %s\n' "$backup"
