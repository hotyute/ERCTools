#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-retire-rota-playground-fo6sZBGhJg'
readonly live=/var/www/erc/public/index.php
origin() { local path=$1; shift; curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "$@" "https://erchub.co.uk/$path"; }

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
[[ -f "$live" && ! -L "$live" && $(realpath "${live%/*}") == "${live%/*}" ]]
[[ -f "$upload/index.php" && ! -L "$upload/index.php" && $(stat -c %U "$upload/index.php") == sam ]]
printf '%s  %s\n' '1fe347c194fd751b4e55d2585aa9002a2fdd76d2e98ef96ab5a7fe0d74f2233b' "$live" | sha256sum -c --strict -
origin health >/dev/null
php-fpm8.5 -t
backup=$(mktemp -d /var/backups/erc-hub/patches/rota-playground-links-20261124-XXXXXX)
cp -a -- "$live" "$backup/original.php"
install -m 0600 "$upload/index.php" "$backup/release.php"
printf '%s  %s\n' '2a63adfcce86489663a575795629339c7080496ace130d677a4f2efa3f521616' "$backup/release.php" | sha256sum -c --strict -
/usr/bin/php -l "$backup/release.php"
staged=$(mktemp "${live%/*}/.rota-playground-links-XXXXXX")
replaced=0
rollback() {
  local status=$?
  trap - ERR
  if (( replaced )); then
    cp -a -- "$backup/original.php" "$staged"
    mv -T -- "$staged" "$live"
    systemctl reload php8.5-fpm.service
  fi
  rm -f -- "$staged"
  printf 'Rota link release stopped. Backup: %s\n' "$backup" >&2
  exit "$status"
}
trap rollback ERR
cp -a -- "$live" "$staged"
cat "$backup/release.php" > "$staged"
mv -T -- "$staged" "$live"
replaced=1
systemctl reload php8.5-fpm.service
cmp "$backup/release.php" "$live"
[[ ! -e /var/www/erc/public/assets/admin-rota-lab.js && ! -e /var/www/erc/views/admin-rota-lab.php ]]
response=$(origin 'admin/playground/rota-lab?month=2026-11' -o /dev/null -w '%{http_code} %{redirect_url}')
printf 'Retired path, signed out: %s\n' "$response"
[[ "$response" == '302 https://erchub.co.uk/login' ]]
origin health
trap - ERR
printf '\nLegacy Rota Playground redirect removed. Backup: %s\n' "$backup"
