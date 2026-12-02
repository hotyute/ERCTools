#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-rota-swap-links-20261122-j5akkYNIEX'
readonly target=/var/www/erc
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly migration=database/migrations/20261122-rota-shift-swap-links.sql
readonly repository=src/RotaShiftSwapRepository.php
readonly verifier=runtime/rota-swap-links-20261122/verify-native.php
readonly -a files=("$migration" "$repository" database/schema.sql src/RotaRepository.php src/LeaveRepository.php src/ObserverAccess.php public/index.php views/rota.php public/assets/rota.js public/assets/app.css)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/rota-swap-links-20261122-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
(cd "$backup"; printf '%s  %s\n' 'c6da617e82c049a4cd2fe0fd6a8b7f21ecfc844437a112c871d235d079d9a10c' release.tar '2bccfb0aa09743ab1b488fe0e14971ae5bf5f7bfa4499db364854054ea864208' base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
for file in "${files[@]}"; do
  [[ ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if [[ "$file" == "$migration" || "$file" == "$repository" ]]; then
    [[ ! -e "$target/$file" ]]
  else
    [[ -f "$target/$file" ]]
  fi
done
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}" "$verifier"; do
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done
/usr/bin/php -d zend.exception_ignore_args=1 "$release/$verifier" sandbox "$release" "$target" "$admin_config" "$release/$migration"
if [[ "${1:-}" == "--preflight" ]]; then
  printf 'Rota shift swap release preflight passed. Staged at %s.\n' "$backup"
  exit 0
fi

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    if [[ "$file" == "$migration" || "$file" == "$repository" ]]; then
      if [[ -f "$target/$file" ]]; then mv -T "$target/$file" "$backup/installed-${file##*/}" || restore_failed=1; fi
      continue
    fi
    restore=$(mktemp "$target/${file%/*}/.rota-swap-links-restore-XXXXXX") &&
      cp -a "$backup/original/$file" "$restore" &&
      mv -T "$restore" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Rota shift swap release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.rota-swap-links-XXXXXX")
  if [[ "$file" == "$migration" || "$file" == "$repository" ]]; then
    install -o root -g www-data -m 0640 "$release/$file" "${staged[$index]}"
  else
    install -d -m 0700 "$backup/original/${file%/*}"
    cp -a "$target/$file" "$backup/original/$file"
    cp -a "$target/$file" "${staged[$index]}"
    cat "$release/$file" > "${staged[$index]}"
  fi
done
{ printf '%s\n' 'SET SESSION lock_wait_timeout = 15;'; cat "$release/$migration"; } > "$backup/migration.sql"
/usr/bin/php "$target/deploy/server/apply-schema.php" "$admin_config" "$backup/migration.sql" "$backup/database.sql"
[[ -s "$backup/database.sql" ]]
ERC_HUB_CONFIG=/etc/erc-hub/config.php /usr/bin/php -d zend.exception_ignore_args=1 "$release/$verifier" installed "$release" "$target" "$admin_config" "$release/$migration"
for index in "${!files[@]}"; do
  replaced+=("${files[$index]}")
  mv -T "${staged[$index]}" "$target/${files[$index]}"
done
systemctl reload php8.5-fpm.service
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
for asset in app.css rota.js; do
  version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/public/assets/$asset"
done
origin health
trap - ERR
printf '\nRota shift swap links published. Backup: %s\n' "$backup"
