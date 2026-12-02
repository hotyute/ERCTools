#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-calendar-bank-holidays-20261120-li2G2PUEty'
readonly target=/var/www/erc
readonly app_config=/etc/erc-hub/config.php
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly migration=database/migrations/20261120-event-calendar-bank-holidays.sql
readonly -a files=(src/EventCalendarRepository.php src/RotaRepository.php views/event-calendar.php public/assets/event-calendar.css public/assets/event-calendar.js database/schema.sql "$migration")

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/event-calendar-bank-holidays-20261120-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
cd "$backup"
printf '%s  %s\n' '9ba5a32dc89124565b1da731ad3a1e2eb1824876e60f7718bfd5ae40b149c2f1' release.tar '5e75a3987fb2d1cfbf37509478927e06898302f2595aeed081e2b386d0f2f094' base.sha256 | sha256sum -c -
cd "$target"
sha256sum -c "$backup/base.sha256"
[[ ! -e "$target/$migration" && ! -L "$target/$migration" ]]
for file in "${files[@]}"; do
  [[ ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if [[ "$file" != "$migration" ]]; then [[ -f "$target/$file" ]]; fi
done
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done
for dependency in Database.php ObserverAccess.php TextFormatting.php RotaTextSizes.php PortalSettingsRepository.php; do
  install -m 0600 "$target/src/$dependency" "$release/src/$dependency"
done
/usr/bin/php "$release/tests/test_event_calendar_mysql.php" "$release" "$app_config" "$admin_config"

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    # An additive nullable column can stay in place if application files are restored.
    if [[ "$file" == "$migration" ]]; then
      if [[ -f "$target/$file" ]]; then mv -T "$target/$file" "$backup/installed-migration.sql" || restore_failed=1; fi
      continue
    fi
    restored=$(mktemp "$target/${file%/*}/.event-calendar-bank-holidays-restore-XXXXXX") &&
      cp -a "$backup/original/$file" "$restored" &&
      mv -T "$restored" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Event Calendar Bank Holiday deployment stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file=${files[$index]}
  staged[$index]=$(mktemp "$target/${file%/*}/.event-calendar-bank-holidays-XXXXXX")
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
/usr/bin/php "$release/tests/test_event_calendar_mysql.php" "$target" "$app_config" "$admin_config" --installed
for file in "${files[@]}"; do
  cmp "$target/$file" "$release/$file"
  if [[ "$file" == public/assets/* ]]; then
    version=$(stat -c '%Y-%s' "$target/$file")
    origin "${file#public/}?v=$version" > "$backup/${file##*/}.served"
    cmp "$backup/${file##*/}.served" "$release/$file"
  fi
done
origin health
trap - ERR
printf '\nEvent Calendar Bank Holidays published. Backup: %s\n' "$backup"
