#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
[[ $1 =~ ^/tmp/erc-overview-notices-[A-Za-z0-9]{10}$ && $2 =~ ^[a-f0-9]{64}$ && $3 =~ ^[a-f0-9]{64}$ ]]
readonly source="$1/app.css" previous_hash="$2" current_hash="$3"
readonly target=/var/www/erc/public/assets/app.css
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9

origin() {
  curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"
}

[[ -f "$source" && ! -L "$source" && $(stat -c %U "$source") == sam ]]
[[ -f "$target" && ! -L "$target" ]]
printf '%s  %s\n' "$previous_hash" "$target" "$current_hash" "$source" | sha256sum -c --strict -
origin health >/dev/null
backup=$(mktemp -d /var/backups/erc-hub/patches/overview-notice-layout-20261127-XXXXXX)
cp -a "$target" "$backup/app.css"
staged=$(mktemp "${target%/*}/.overview-notices-XXXXXX")
replaced=0

rollback() {
  status=$?
  trap - ERR
  if [[ "$replaced" == 1 ]]; then
    cp -a "$backup/app.css" "$staged" && mv -T "$staged" "$target"
  else
    rm -f -- "$staged"
  fi
  printf 'Notice layout publication failed. Backup: %s\n' "$backup" >&2
  exit "$status"
}
trap rollback ERR
cp -a "$target" "$staged"
cat "$source" > "$staged"
printf '%s  %s\n' "$current_hash" "$staged" | sha256sum -c --strict -
mv -T "$staged" "$target"
replaced=1
version=$(stat -c '%Y-%s' "$target")
origin "assets/app.css?v=$version" > "$backup/served-app.css"
printf '%s  %s\n' "$current_hash" "$backup/served-app.css" | sha256sum -c --strict -
origin health
trap - ERR
printf '\nOverview notice layout published. Backup: %s\n' "$backup"
