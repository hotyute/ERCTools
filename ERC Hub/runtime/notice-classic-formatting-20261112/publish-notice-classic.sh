#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/home/sam/.erc-hub-upload/notice-classic-formatting-1794481610'
readonly target=/var/www/erc
readonly -a files=(public/assets/app.css public/assets/notice-board-views.js views/notice-board.php)
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
for name in notice-classic.tar notice-classic-base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/notice-classic-formatting-20261112-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/notice-classic.tar" "$backup/notice-classic.tar"
install -m 0600 "$upload/notice-classic-base.sha256" "$backup/notice-classic-base.sha256"
cd "$backup"
printf '%s  %s\n' 'eaa3f0d97a644bf29a6935a28e7ce014d3be4b8b48aa9b89b03cba756aedc17c' notice-classic.tar '9eef643d92982c520a93636b5972a017ddb0d5ac8218a1b3232a58867a6e24ef' notice-classic-base.sha256 | sha256sum -c -
cd "$target"
sha256sum -c "$backup/notice-classic-base.sha256"
for file in "${files[@]}"; do
  [[ -f "$target/$file" && ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
done
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/notice-classic.tar" --no-same-owner -C "$release"
/usr/bin/php -l "$release/views/notice-board.php"

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    restored=$(mktemp "$target/${file%/*}/.notice-classic-restore-XXXXXX") &&
      cp -a "$backup/original/$file" "$restored" &&
      mv -T "$restored" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Classic formatting deployment stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file=${files[$index]}
  staged[$index]=$(mktemp "$target/${file%/*}/.notice-classic-XXXXXX")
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
for file in "${files[@]}"; do
  cmp "$target/$file" "$release/$file"
  if [[ "$file" == public/assets/* ]]; then
    version=$(stat -c '%Y-%s' "$target/$file")
    status=$(curl --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 -o "$backup/${file##*/}.served" -w '%{http_code}' "https://erchub.co.uk/${file#public/}?v=$version")
    if [[ "$status" == 200 ]]; then cmp "$backup/${file##*/}.served" "$release/$file"; else [[ "$status" == 403 ]]; fi
  fi
done
origin health
trap - ERR
printf '\nClassic Notice Board formatting published. Backup: %s\n' "$backup"
