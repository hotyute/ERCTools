#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/home/sam/.erc-hub-upload/daily-tasks-shift-dropdown-1794315628'
readonly target=/var/www/erc
readonly app_config=/etc/erc-hub/config.php
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly -a files=(views/daily-tasks.php public/assets/daily-tasks.js public/assets/daily-tasks.css)
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
for name in dropdown.tar dropdown-base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
cd "$upload"
printf '%s  %s\n' 'd20960399852baf75f8e6803a3ca3286e6896d5fca48f7a1e1812a67fa19fc95' dropdown.tar 'eed1142cba1deeda11b7be82b22fd7e3ded1b5a917eb756affdf5e8ee95fbc28' dropdown-base.sha256 | sha256sum -c -
cd "$target"
sha256sum -c "$upload/dropdown-base.sha256"
for file in "${files[@]}"; do
  [[ -f "$target/$file" && ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
done
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
origin health >/dev/null
php-fpm8.5 -t
backup=$(mktemp -d /var/backups/erc-hub/patches/daily-tasks-shift-dropdown-20261110-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
tar -xf "$upload/dropdown.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file" >/dev/null; fi
done
install -d -m 0700 "$release/src"
for dependency in Database.php ObserverAccess.php RotaTextSizes.php PermissionRepository.php RotaRepository.php DailyTaskRepository.php; do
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
    restored=$(mktemp "$target/${file%/*}/.daily-tasks-restore-XXXXXX") &&
      cp -a "$backup/original/$file" "$restored" &&
      mv -T "$restored" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Daily Tasks shift dropdown deployment stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file=${files[$index]}
  install -d -m 0700 "$backup/original/${file%/*}"
  cp -a "$target/$file" "$backup/original/$file"
  staged[$index]=$(mktemp "$target/${file%/*}/.daily-tasks-calendar-XXXXXX")
  cp -a "$target/$file" "${staged[$index]}"
  cat "$release/$file" > "${staged[$index]}"
done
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
printf '\nDaily Tasks shift dropdown published. Backup: %s\n' "$backup"
