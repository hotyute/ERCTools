#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/home/sam/.erc-hub-upload/daily-tasks-live-1794486204'
readonly target=/var/www/erc
readonly app_config=/etc/erc-hub/config.php
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly -a files=(src/LiveUpdateRepository.php src/ObserverAccess.php src/DailyTaskRepository.php views/daily-tasks.php public/assets/daily-tasks.js public/index.php)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
for name in daily-tasks-live.tar daily-tasks-live-base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/daily-tasks-live-20261112-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/daily-tasks-live.tar" "$backup/daily-tasks-live.tar"
install -m 0600 "$upload/daily-tasks-live-base.sha256" "$backup/daily-tasks-live-base.sha256"
cd "$backup"
printf '%s  %s\n' '00cda806c8b23caf875ecf546d4c916f7cd10804c44521aade4cc0cdd5fdb487' daily-tasks-live.tar 'bb94696eada2318ca086012d16ce29248c8f16f66b69c67cc2f321717919c03b' daily-tasks-live-base.sha256 | sha256sum -c -
cd "$target"
sha256sum -c "$backup/daily-tasks-live-base.sha256"
for file in "${files[@]}"; do
  [[ -f "$target/$file" && ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
done
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/daily-tasks-live.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done
for dependency in Database.php RotaRepository.php RotaTextSizes.php PermissionRepository.php; do
  install -m 0600 "$target/src/$dependency" "$release/src/$dependency"
done
/usr/bin/php "$release/tests/test_daily_tasks.php" "$release" "$app_config" "$admin_config"

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    restored=$(mktemp "$target/${file%/*}/.daily-tasks-live-restore-XXXXXX") &&
      cp -a "$backup/original/$file" "$restored" &&
      mv -T "$restored" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Daily Tasks deployment stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file=${files[$index]}
  staged[$index]=$(mktemp "$target/${file%/*}/.daily-tasks-live-XXXXXX")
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
for file in "${files[@]}"; do
  cmp "$target/$file" "$release/$file"
done
version=$(stat -c '%Y-%s' "$target/public/assets/daily-tasks.js")
origin "assets/daily-tasks.js?v=$version" > "$backup/served.js"
cmp "$backup/served.js" "$release/public/assets/daily-tasks.js"
origin health
trap - ERR
printf '\nDaily Tasks live updates published. Backup: %s\n' "$backup"
