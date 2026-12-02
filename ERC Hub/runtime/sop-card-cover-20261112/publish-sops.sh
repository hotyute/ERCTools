#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly source='/home/sam/.erc-hub-upload/sop-card-cover-1794483372/sops.css'
readonly target=/var/www/erc/public/assets/sops.css
readonly previous='88c75c07181bd76c0f8a2e6782273e47986233fffcd6671a245c32094fb5615f'
readonly expected='27cbc09283bd8ce1c15cbb12c8cf7ab50b51bf8f718c67ac619e7ad85c3cb417'

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
file_hash() { sha256sum -- "$1" | cut -d ' ' -f 1; }
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
[[ -f "$source" && ! -L "$source" && $(stat -c %U "$source") == sam ]]
[[ -f "$target" && ! -L "$target" ]]
[[ $(file_hash "$source") == "$expected" ]]
[[ $(file_hash "$target") == "$previous" ]]
origin health >/dev/null
backup=$(mktemp -d /var/backups/erc-hub/patches/sop-card-cover-20261112-XXXXXX)
cp -a "$target" "$backup/sops.css"
staged=$(mktemp "${target%/*}/.sops.css-XXXXXX")
changed=0
rollback() {
  status=$?
  trap - ERR
  set +e
  if [[ "$changed" == 1 ]]; then
    cp -a "$backup/sops.css" "$staged" && mv -T "$staged" "$target"
  else
    rm -f -- "$staged"
  fi
  printf 'SOP stylesheet publication stopped. Backup: %s\n' "$backup" >&2
  exit "$status"
}
trap rollback ERR
cp -a "$target" "$staged"
cat "$source" > "$staged"
[[ $(file_hash "$staged") == "$expected" ]]
changed=1
mv -T "$staged" "$target"
version=$(stat -c '%Y-%s' "$target")
served_hash=$(origin "assets/sops.css?v=$version" | sha256sum | cut -d ' ' -f 1)
[[ "$served_hash" == "$expected" ]]
origin health
trap - ERR
printf '\nCompact SOP card bars published. Backup: %s\n' "$backup"
