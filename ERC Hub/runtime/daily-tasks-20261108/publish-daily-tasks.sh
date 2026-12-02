#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/home/sam/.erc-hub-upload/daily-tasks-release-1794168216'
readonly target=/var/www/erc
readonly app_config=/etc/erc-hub/config.php
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly -a files=(src/DailyTaskRepository.php src/DailyTaskRoutes.php views/daily-tasks.php public/assets/daily-tasks.css public/assets/daily-tasks.js database/migrations/20261108-daily-tasks.sql src/RotaRepository.php src/PermissionRepository.php src/SiteEditorRepository.php src/bootstrap.php public/index.php views/layout.php)
readonly -a new_files=(src/DailyTaskRepository.php src/DailyTaskRoutes.php views/daily-tasks.php public/assets/daily-tasks.css public/assets/daily-tasks.js database/migrations/20261108-daily-tasks.sql)
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
for name in daily-tasks-release.tar daily-tasks-base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
cd "$upload"
printf '%s  %s\n' '80a226b1b82588b9bc7c5aa39e7a5678c00fb98aa61a2b65e6a9ff00b6491db6' daily-tasks-release.tar '9f4b14fedbbceca470ae1face092c82241c2d55ec72442a3a77c1170d79ac52f' daily-tasks-base.sha256 | sha256sum -c -
cd "$target"
sha256sum -c "$upload/daily-tasks-base.sha256"
for file in "${new_files[@]}"; do [[ ! -e "$target/$file" && ! -L "$target/$file" ]]; done
for file in "${files[@]}"; do
  [[ ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
done
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
origin health >/dev/null
php-fpm8.5 -t
backup=$(mktemp -d /var/backups/erc-hub/patches/daily-tasks-20261108-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
tar -xf "$upload/daily-tasks-release.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file" >/dev/null; fi; done
for dependency in Database.php ObserverAccess.php RotaTextSizes.php; do
  install -m 0600 "$target/src/$dependency" "$release/src/$dependency"
done
/usr/bin/php "$release/tests/test_daily_tasks.php" "$release" "$app_config" "$admin_config"
file_mode() { if [[ "$1" == public/assets/* ]]; then printf 0644; else printf 0640; fi; }
file_hash() { sha256sum -- "$1" | cut -d ' ' -f 1; }
declare -a staged=()
changed=0
rollback() {
  status=$?
  trap - ERR
  if [[ "$changed" == 1 ]]; then
    for ((index=${#files[@]}-1; index>=0; index--)); do
      file=${files[$index]}
      if [[ -f "$backup/original/$file" ]]; then
        install -o root -g www-data -m "$(file_mode "$file")" "$backup/original/$file" "${staged[$index]}"
        mv -T "${staged[$index]}" "$target/$file"
      elif [[ -f "$target/$file" ]]; then
        mv -T "$target/$file" "$backup/failed-${file##*/}"
      fi
    done
    systemctl reload php8.5-fpm.service || true
  fi
  printf 'Daily Tasks deployment stopped. Backup directory: %s\n' "$backup" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file=${files[$index]}
  if [[ -f "$target/$file" ]]; then
    install -d -m 0700 "$backup/original/${file%/*}"
    cp -a "$target/$file" "$backup/original/$file"
  fi
  staged[$index]=$(mktemp "$target/${file%/*}/.daily-tasks-XXXXXX")
  install -o root -g www-data -m "$(file_mode "$file")" "$release/$file" "${staged[$index]}"
done
/usr/bin/php "$release/deploy/server/apply-schema.php" "$admin_config" "$release/database/migrations/20261108-daily-tasks.sql" "$backup/database.sql"
[[ -s "$backup/database.sql" ]]
chmod 0600 "$backup/database.sql"
changed=1
for index in "${!files[@]}"; do mv -T "${staged[$index]}" "$target/${files[$index]}"; done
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
status=$(curl --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 -o /dev/null -w '%{http_code}' https://erchub.co.uk/resources/daily-tasks)
[[ "$status" == 302 || "$status" == 303 ]]
trap - ERR
printf '\nDaily Tasks published. Backup: %s\n' "$backup"