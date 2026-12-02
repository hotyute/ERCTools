#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-rota-day-shift-type-20261119-XuEDiWhuZh'
readonly target=/var/www/erc
readonly app_config=/etc/erc-hub/config.php
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly migration=database/migrations/20261119-rota-day-shift-types.sql
readonly -a files=("$migration" database/schema.sql src/RotaRepository.php src/LeaveRepository.php src/DailyTaskRepository.php src/EmployeeShiftRoutes.php views/rota.php public/assets/rota.js public/assets/app.css public/assets/daily-tasks.js)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/rota-day-shift-type-20261119-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
(cd "$backup"; printf '%s  %s\n' 'b2462a5d788f677ef2ca1bd80cbf9c5db10ec977e120fcd251516c9b06f45d85' release.tar 'fcb6bb4470a194551d23cd6bc600b09ef635a079ffafb5fde1adb5b987341f82' base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
[[ ! -e "$target/$migration" ]]
for file in "${files[@]}"; do
  [[ ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if [[ "$file" != "$migration" ]]; then [[ -f "$target/$file" ]]; fi
done
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done
dependencies=(
  src/Database.php src/ObserverAccess.php src/RotaTextSizes.php src/EmployeeShiftRepository.php src/NotificationRepository.php
  src/PortalSettingsRepository.php src/PermissionRepository.php src/LiveUpdateRepository.php
  src/TextFormatting.php src/FormattedText.php
  database/migrations/20261108-daily-tasks.sql
  database/migrations/20261108-daily-task-schedules.sql
  database/migrations/20261108-daily-task-revisions.sql
  database/migrations/20261108-daily-task-assignment-requests.sql
  database/migrations/20261110-daily-task-shift-types.sql
  database/migrations/20261111-daily-task-shared-shifts.sql
  database/migrations/20261115-daily-task-skips.sql
  database/migrations/20261117-daily-task-links.sql
  database/migrations/20261117-daily-task-instructions-formatting.sql
  database/migrations/20261119-daily-task-discrepancies.sql
)
(cd "$target"; cp -a --parents -- "${dependencies[@]}" "$release")
/usr/bin/php "$release/tests/test_daily_tasks.php" "$release" "$app_config" "$admin_config"

/usr/bin/php "$release/verify-rota.php" "$release" "$app_config" "$admin_config"

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    if [[ "$file" == "$migration" ]]; then
      if [[ -f "$target/$file" ]]; then mv -T "$target/$file" "$backup/installed-migration.sql" || restore_failed=1; fi
      continue
    fi
    restore=$(mktemp "$target/${file%/*}/.rota-day-shift-type-restore-XXXXXX") &&
      cp -a "$backup/original/$file" "$restore" &&
      mv -T "$restore" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Daily Tasks release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.rota-day-shift-type-XXXXXX")
  if [[ "$file" == "$migration" ]]; then
    install -o root -g www-data -m 0640 "$release/$file" "${staged[$index]}"
  else
    install -d -m 0700 "$backup/original/${file%/*}"
    cp -a "$target/$file" "$backup/original/$file"
    cp -a "$target/$file" "${staged[$index]}"
    cat "$release/$file" > "${staged[$index]}"
  fi
done
{ printf '%s\n' 'SET SESSION lock_wait_timeout = 15;'; cat "$release/$migration"; } > "$backup/migration.sql"
/usr/bin/php "$release/deploy/server/apply-schema.php" "$admin_config" "$backup/migration.sql" "$backup/database.sql"
[[ -s "$backup/database.sql" ]]
for index in "${!files[@]}"; do
  replaced+=("${files[$index]}")
  mv -T "${staged[$index]}" "$target/${files[$index]}"
done
systemctl reload php8.5-fpm.service
/usr/bin/php "$release/tests/test_daily_tasks.php" "$target" "$app_config" "$admin_config" --installed
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
for asset in app.css rota.js daily-tasks.js; do
  version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/public/assets/$asset"
done
origin health
trap - ERR
printf '\nRota Shift Type and Daily Tasks published. Backup: %s\n' "$backup"
