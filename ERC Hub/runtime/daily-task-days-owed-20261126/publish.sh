#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
[[ $1 =~ ^/tmp/erc-days-owed-blocks-[A-Za-z0-9]{10}$ ]]
[[ $2 =~ ^[a-f0-9]{64}$ && $3 =~ ^[a-f0-9]{64}$ ]]
readonly upload="$1" release_hash="$2" base_hash="$3"
readonly target=/var/www/erc app_config=/etc/erc-hub/config.php
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly -a files=(src/RotaRepository.php)
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/daily-task-days-owed-20261126-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
for name in release.tar base.sha256; do install -m 0600 "$upload/$name" "$backup/$name"; done
(cd "$backup"; printf '%s  %s\n' "$release_hash" release.tar "$base_hash" base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
for file in "${files[@]}"; do
  [[ -f "$target/$file" && ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
done
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  [[ -f "$release/$file" && ! -L "$release/$file" ]]
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done
/usr/bin/php "$release/tests/test_daily_tasks.php" "$release" "$app_config" "$admin_config"

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for ((index = ${#replaced[@]} - 1; index >= 0; index--)); do
    file="${replaced[$index]}"
    restore=$(mktemp "$target/${file%/*}/.mixed-blocks-restore-XXXXXX") &&
      cp -a -- "$backup/original/$file" "$restore" &&
      mv -T -- "$restore" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Mixed shift-block release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.mixed-blocks-XXXXXX")
  install -d -m 0700 "$backup/original/${file%/*}"
  cp -a -- "$target/$file" "$backup/original/$file"
  cp -a -- "$target/$file" "${staged[$index]}"
  cat "$release/$file" > "${staged[$index]}"
done
for index in "${!files[@]}"; do
  mv -T -- "${staged[$index]}" "$target/${files[$index]}"
  replaced+=("${files[$index]}")
done
systemctl reload php8.5-fpm.service
/usr/bin/php "$release/tests/test_daily_tasks.php" "$target" "$app_config" "$admin_config" --installed
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
version=$(stat -c '%Y-%s' "$target/public/assets/daily-tasks.js")
origin "assets/daily-tasks.js?v=$version" > "$backup/served-daily-tasks.js"
cmp "$backup/served-daily-tasks.js" "$release/public/assets/daily-tasks.js"
runuser -u www-data -- env ERC_HUB_CONFIG=/etc/erc-hub/config.php php <<'PHP'
<?php
require '/var/www/erc/src/bootstrap.php';
$actor = hub_db()->query("SELECT id, position FROM users WHERE position = 'Administrator' AND active = 1 ORDER BY id LIMIT 1")->fetch();
$actor += (new ERCHub\PermissionRepository(hub_db()))->flagsFor($actor);
$now = new DateTimeImmutable('today', new DateTimeZone((string) hub_config('app.timezone', 'Europe/London')));
$today = $now->format('Y-m-d');
$board = hub_daily_tasks()->board($actor, $today, 'recurring');
$count = 0;
foreach ($board['rules'] as $rule) {
    if ($rule['schedule']['frequency'] !== 'shift_block') continue;
    if (array_keys($rule['schedule']['block_lengths']) !== ['shift', 'office']) {
        throw new RuntimeException('A saved rule did not load with a combined Shift Work block.');
    }
    ++$count;
}
hub_daily_tasks()->board($actor, $now->modify('+1 day')->format('Y-m-d'), 'team', 'calendar');
$lengths = hub_portal_settings()->rotaShiftBlockLengths();
$user = $actor;
$activeTab = 'shifts';
$adminData = ['employee_shifts' => hub_employee_shifts()->overview($actor)];
ob_start();
require '/var/www/erc/views/admin-employee-shifts.php';
$html = ob_get_clean();
if (!str_contains($html, 'aria-label="Shift Work block length"') || !str_contains($html, 'aria-label="Office block length"')) {
    throw new RuntimeException('Combined block lengths did not render.');
}
echo "Shift Work length: {$lengths['shift']}. Existing block rules verified: $count.\n";
PHP
origin health
echo
runuser -u www-data -- env ERC_HUB_CONFIG=/etc/erc-hub/config.php php < "$release/runtime/daily-task-days-owed-20261126/restore-planned-shifts.php"
trap - ERR
printf '\nDays Owed shift plans published. Backup: %s\n' "$backup"
