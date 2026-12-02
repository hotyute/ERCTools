#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-daily-task-staffed-shifts-20261120-LCYMSOEQQ0'
readonly target=/var/www/erc
readonly app_config=/etc/erc-hub/config.php
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly -a files=(src/DailyTaskRepository.php views/event-calendar.php public/assets/daily-tasks.js)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/daily-task-staffed-shifts-20261120-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
(cd "$backup"; printf '%s  %s\n' '76c8449c5ee3ee9fc5f24ccdd7a8dbcb43559c6deb4284b2edda4961d32a2be7' release.tar 'd326034a7f4da561cc580b744bd8450e368acef28dfcccfde8e5cb9bc7cae1bb' base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  [[ -f "$target/$file" && ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    restore=$(mktemp "$target/${file%/*}/.daily-task-staffed-shifts-restore-XXXXXX") &&
      cp -a "$backup/original/$file" "$restore" &&
      mv -T "$restore" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Daily Tasks and Calendar labels release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.daily-task-staffed-shifts-XXXXXX")
  install -d -m 0700 "$backup/original/${file%/*}"
  cp -a "$target/$file" "$backup/original/$file"
  cp -a "$target/$file" "${staged[$index]}"
  cat "$release/$file" > "${staged[$index]}"
done
for index in "${!files[@]}"; do
  replaced+=("${files[$index]}")
  mv -T "${staged[$index]}" "$target/${files[$index]}"
done
systemctl reload php8.5-fpm.service
/usr/bin/php "$release/tests/test_daily_tasks.php" "$target" "$app_config" "$admin_config" --installed
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
asset=daily-tasks.js
version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
origin "assets/$asset?v=$version" > "$backup/served-$asset"
cmp "$backup/served-$asset" "$release/public/assets/$asset"
origin health
trap - ERR
printf '\nDaily Tasks and Calendar labels published. Backup: %s\n' "$backup"
