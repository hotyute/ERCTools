#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/home/sam/.erc-hub-upload/daily-tasks-calendar-grouping-1794171220'
readonly target=/var/www/erc
readonly app_config=/etc/erc-hub/config.php
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly migration=database/migrations/20261108-daily-task-revisions.sql
readonly -a files=(src/DailyTaskRepository.php views/daily-tasks.php public/assets/daily-tasks.css public/assets/daily-tasks.js "$migration")
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
for name in schedules.tar schedules-base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/daily-tasks-calendar-grouping-20261108-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/schedules.tar" "$backup/schedules.tar"
install -m 0600 "$upload/schedules-base.sha256" "$backup/schedules-base.sha256"
cd "$backup"
printf '%s  %s\n' '31f9f8a060eca8b62627a6aef03c979f9cd85811f344d5ad7c1a926e775db14e' schedules.tar '9b1e142a46b03a126557e707383977029aeaa18f47be5a6cee15b10f3a4d6552' schedules-base.sha256 | sha256sum -c -
cd "$target"
sha256sum -c "$backup/schedules-base.sha256"
[[ ! -e "$target/$migration" && ! -L "$target/$migration" ]]
for file in "${files[@]}"; do
  [[ ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if [[ "$file" != "$migration" ]]; then [[ -f "$target/$file" ]]; fi
done
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/schedules.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file" >/dev/null; fi
done
for dependency in Database.php ObserverAccess.php RotaTextSizes.php PermissionRepository.php RotaRepository.php; do
  install -m 0600 "$target/src/$dependency" "$release/src/$dependency"
done
/usr/bin/php "$release/tests/test_daily_tasks.php" "$release" "$app_config" "$admin_config"
file_hash() { sha256sum -- "$1" | cut -d ' ' -f 1; }
declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    if [[ "$file" == "$migration" ]]; then
      if [[ -f "$target/$file" ]]; then mv -T "$target/$file" "$backup/failed-migration.sql" || restore_failed=1; fi
      continue
    fi
    restored=$(mktemp "$target/${file%/*}/.daily-schedules-restore-XXXXXX") &&
      cp -a "$backup/original/$file" "$restored" &&
      mv -T "$restored" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Daily Tasks schedules deployment stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file=${files[$index]}
  staged[$index]=$(mktemp "$target/${file%/*}/.daily-schedules-XXXXXX")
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
for file in "${files[@]}"; do
  [[ $(file_hash "$target/$file") == $(file_hash "$release/$file") ]]
  if [[ "$file" == public/assets/* ]]; then
    served=$(origin "${file#public/}" | sha256sum | cut -d ' ' -f 1)
    [[ "$served" == $(file_hash "$release/$file") ]]
  fi
done
origin health
status=$(curl --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 -o /dev/null -w '%{http_code}' 'https://erchub.co.uk/resources/daily-tasks?view=recurring')
[[ "$status" == 302 || "$status" == 303 ]]
trap - ERR
printf '\nDaily Tasks calendar grouping and recurring edits published. Backup: %s\n' "$backup"
/usr/bin/php "$release/runtime/daily-tasks-calendar-grouping-20261108/repair-windows-updates.php" "$target" "$app_config"
