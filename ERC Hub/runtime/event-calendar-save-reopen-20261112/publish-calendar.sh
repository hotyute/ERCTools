#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly source='/home/sam/.erc-hub-upload/event-calendar-save-reopen-1794482746/event-calendar.js'
readonly target=/var/www/erc/public/assets/event-calendar.js
readonly previous='8c515aa59e006668b178fddd09347caa4cdc3e13e8e30bfed84b14c9f2aff6f2'
readonly expected='09309e7b5c54fc026b2f607642312767cb42d0eae4122b6a138dcc4bb21631cd'

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
file_hash() { sha256sum -- "$1" | cut -d ' ' -f 1; }
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
[[ -f "$source" && ! -L "$source" && $(stat -c %U "$source") == sam ]]
[[ -f "$target" && ! -L "$target" ]]
[[ $(file_hash "$source") == "$expected" ]]
[[ $(file_hash "$target") == "$previous" ]]
origin health >/dev/null
backup=$(mktemp -d /var/backups/erc-hub/patches/event-calendar-save-reopen-20261112-XXXXXX)
cp -a "$target" "$backup/event-calendar.js"
staged=$(mktemp "${target%/*}/.event-calendar.js-XXXXXX")
changed=0
rollback() {
  status=$?
  trap - ERR
  set +e
  if [[ "$changed" == 1 ]]; then
    cp -a "$backup/event-calendar.js" "$staged" && mv -T "$staged" "$target"
  else
    rm -f -- "$staged"
  fi
  printf 'Calendar publication stopped. Backup: %s\n' "$backup" >&2
  exit "$status"
}
trap rollback ERR
cp -a "$target" "$staged"
cat "$source" > "$staged"
[[ $(file_hash "$staged") == "$expected" ]]
changed=1
mv -T "$staged" "$target"
version=$(stat -c '%Y-%s' "$target")
served_hash=$(origin "assets/event-calendar.js?v=$version" | sha256sum | cut -d ' ' -f 1)
[[ "$served_hash" == "$expected" ]]
origin health
trap - ERR
printf '\nEvent Calendar save fix published. Backup: %s\n' "$backup"
