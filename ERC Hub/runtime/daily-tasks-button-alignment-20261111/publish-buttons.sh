#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly source='/home/sam/.erc-hub-upload/daily-tasks-button-alignment-1794439744/daily-tasks.css'
readonly target=/var/www/erc/public/assets/daily-tasks.css
readonly previous='8bf104142533212f158bffc224070ac63a8a52d596d71d40312d03c3a29097ea'
readonly expected='cd7d36634bc6f67b2fd6d715773ab39f82734e188786f2c95667aa34929348f9'
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
file_hash() { sha256sum -- "$1" | cut -d ' ' -f 1; }
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
[[ -f "$source" && ! -L "$source" && $(stat -c %U "$source") == sam ]]
[[ -f "$target" && ! -L "$target" ]]
[[ $(file_hash "$source") == "$expected" ]]
[[ $(file_hash "$target") == "$previous" ]]
origin health >/dev/null
backup=$(mktemp -d /var/backups/erc-hub/patches/daily-tasks-button-alignment-20261111-XXXXXX)
cp -a "$target" "$backup/daily-tasks.css"
staged=$(mktemp "${target%/*}/.daily-tasks.css-XXXXXX")
changed=0
rollback() {
  status=$?
  trap - ERR
  set +e
  if [[ "$changed" == 1 ]]; then
    cp -a "$backup/daily-tasks.css" "$staged" && mv -T "$staged" "$target"
  else
    rm -f -- "$staged"
  fi
  exit "$status"
}
trap rollback ERR
cp -a "$target" "$staged"
cat "$source" > "$staged"
[[ $(file_hash "$staged") == "$expected" ]]
changed=1
mv -T "$staged" "$target"
version=$(stat -c '%Y-%s' "$target")
served_hash=$(origin "assets/daily-tasks.css?v=$version" | cut -c1- | sha256sum | cut -d ' ' -f 1)
[[ "$served_hash" == "$expected" ]]
origin health
trap - ERR
printf '\nDaily Tasks buttons centred. Backup: %s\n' "$backup"
