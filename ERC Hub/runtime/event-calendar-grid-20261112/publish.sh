#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/home/sam/.erc-hub-upload/event-calendar-grid-1794492381'
readonly target=/var/www/erc/public/assets
readonly -a files=(event-calendar.css event-calendar.js)
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
[[ $(realpath "$target") == "$target" ]]
for name in calendar-grid.tar calendar-grid-base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/event-calendar-grid-20261112-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/calendar-grid.tar" "$backup/calendar-grid.tar"
install -m 0600 "$upload/calendar-grid-base.sha256" "$backup/calendar-grid-base.sha256"
cd "$backup"
printf '%s  %s\n' '9715955db31323848b73ce8fb182dfd12ce05397f8fc5140de12a8f65cee2548' calendar-grid.tar '82c1909739313c1bd422540ef01b275d4b69dd7c3b9ae6feae74a77b1da7e632' calendar-grid-base.sha256 | sha256sum -c -
cd "$target"
sha256sum -c "$backup/calendar-grid-base.sha256"
for file in "${files[@]}"; do
  [[ -f "$target/$file" && ! -L "$target/$file" ]]
done
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
origin health >/dev/null
tar -xf "$backup/calendar-grid.tar" --no-same-owner -C "$release"

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    restored=$(mktemp "$target/.calendar-grid-restore-XXXXXX") &&
      cp -a "$backup/$file" "$restored" &&
      mv -T "$restored" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  printf 'Calendar publication stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file=${files[$index]}
  staged[$index]=$(mktemp "$target/.calendar-grid-XXXXXX")
  cp -a "$target/$file" "$backup/$file"
  cp -a "$target/$file" "${staged[$index]}"
  cat "$release/$file" > "${staged[$index]}"
done
for index in "${!files[@]}"; do
  replaced+=("${files[$index]}")
  mv -T "${staged[$index]}" "$target/${files[$index]}"
done
for file in "${files[@]}"; do
  version=$(stat -c '%Y-%s' "$target/$file")
  origin "assets/$file?v=$version" > "$backup/$file.served"
  cmp "$backup/$file.served" "$release/$file"
done
origin health
trap - ERR
printf '\nEvent Calendar grid fix published. Backup: %s\n' "$backup"
