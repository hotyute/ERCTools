#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
[[ $1 =~ ^/tmp/erc-shift-blocks-[A-Za-z0-9]{10}$ ]]
[[ $2 =~ ^[a-f0-9]{64}$ && $3 =~ ^[a-f0-9]{64}$ ]]
readonly upload="$1" release_hash="$2" base_hash="$3"
readonly target=/var/www/erc app_config=/etc/erc-hub/config.php
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly migration=database/migrations/20261126-daily-task-shift-blocks.sql
readonly -a files=(
  "$migration" database/schema.sql
  src/RotaShiftBlocks.php src/RotaRepository.php src/DailyTaskRepository.php src/DailyTaskRoutes.php
  src/PortalSettingsRepository.php src/EmployeeShiftRepository.php src/EmployeeShiftRoutes.php
  views/admin-employee-shifts.php views/daily-tasks.php
  public/assets/daily-tasks.js public/assets/daily-tasks.css
  public/assets/employee-shifts.js public/assets/employee-shifts.css
)
is_new() { [[ "$1" == "$migration" || "$1" == src/RotaShiftBlocks.php ]]; }

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/daily-task-shift-blocks-20261126-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
for name in release.tar base.sha256; do
  install -m 0600 "$upload/$name" "$backup/$name"
done
(cd "$backup"; printf '%s  %s\n' "$release_hash" release.tar "$base_hash" base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
for file in "${files[@]}"; do
  [[ ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if is_new "$file"; then [[ ! -e "$target/$file" ]]; else [[ -f "$target/$file" ]]; fi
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
    if is_new "$file"; then
      destination="$backup/rolled-back/$file"
      install -d -m 0700 "${destination%/*}" && mv -T -- "$target/$file" "$destination" || restore_failed=1
    else
      restore=$(mktemp "$target/${file%/*}/.shift-blocks-restore-XXXXXX") &&
        cp -a -- "$backup/original/$file" "$restore" &&
        mv -T -- "$restore" "$target/$file" || restore_failed=1
    fi
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Daily Tasks shift-block release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.shift-blocks-XXXXXX")
  if is_new "$file"; then
    install -o root -g www-data -m 0640 "$release/$file" "${staged[$index]}"
  else
    install -d -m 0700 "$backup/original/${file%/*}"
    cp -a -- "$target/$file" "$backup/original/$file"
    cp -a -- "$target/$file" "${staged[$index]}"
    cat "$release/$file" > "${staged[$index]}"
  fi
done
{ printf '%s\n' 'SET SESSION lock_wait_timeout = 15;'; cat "$release/$migration"; } > "$backup/migration.sql"
/usr/bin/php "$release/deploy/server/apply-schema.php" "$admin_config" "$backup/migration.sql" "$backup/database.sql"
[[ -s "$backup/database.sql" ]]
for index in "${!files[@]}"; do
  mv -T -- "${staged[$index]}" "$target/${files[$index]}"
  replaced+=("${files[$index]}")
done
systemctl reload php8.5-fpm.service
/usr/bin/php "$release/tests/test_daily_tasks.php" "$target" "$app_config" "$admin_config" --installed
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
for asset in daily-tasks.js daily-tasks.css employee-shifts.js employee-shifts.css; do
  version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/public/assets/$asset"
done
runuser -u www-data -- env ERC_HUB_CONFIG=/etc/erc-hub/config.php php <<'PHP'
<?php
require '/var/www/erc/src/bootstrap.php';
$actor = hub_db()->query("SELECT id, position FROM users WHERE position = 'Administrator' AND active = 1 ORDER BY id LIMIT 1")->fetch();
$actor += (new ERCHub\PermissionRepository(hub_db()))->flagsFor($actor);
$today = new DateTimeImmutable('today', new DateTimeZone((string) hub_config('app.timezone', 'Europe/London')));
$plan = new ERCHub\RotaShiftBlocks(hub_rota(), hub_portal_settings()->rotaShiftBlockLengths());
$plan->endingBetween($today, $today->modify('+1 week'));
$dailyTasksData = hub_daily_tasks()->board($actor, $today->format('Y-m-d'), 'recurring');
ob_start();
require '/var/www/erc/views/daily-tasks.php';
$html = ob_get_clean();
if (!str_contains($html, 'value="shift_block"') || !str_contains($html, 'data-daily-block-assignment')) {
    throw new RuntimeException('Shift block scheduling and reassignment did not render.');
}
$user = $actor;
$activeTab = 'shifts';
$adminData = ['employee_shifts' => hub_employee_shifts()->overview($actor)];
ob_start();
require '/var/www/erc/views/admin-employee-shifts.php';
$html = ob_get_clean();
if (!str_contains($html, 'data-employee-shift-blocks')) {
    throw new RuntimeException('Shift block settings did not render.');
}
echo "Shift block settings, Rota plan and recurring controls verified on the installed Hub.\n";
PHP
origin health
trap - ERR
printf '\nDaily Tasks shift blocks published. Backup: %s\n' "$backup"
