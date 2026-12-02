#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
[[ $1 =~ ^/tmp/erc-print-pagination-[A-Za-z0-9]{10}$ ]]
[[ $2 =~ ^[a-f0-9]{64}$ && $3 =~ ^[a-f0-9]{64}$ ]]
readonly upload="$1" release_hash="$2" base_hash="$3" target=/var/www/erc
readonly -a files=(public/assets/app.css public/assets/school-monthly.css)
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }

for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/print-pagination-20261128-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
for name in release.tar base.sha256; do install -m 0600 "$upload/$name" "$backup/$name"; done
(cd "$backup"; printf '%s  %s\n' "$release_hash" release.tar "$base_hash" base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
origin health >/dev/null
tar -xf "$backup/release.tar" --no-same-owner -C "$release" -- "${files[@]}"

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restored=0
  for file in "${replaced[@]}"; do
    temp=$(mktemp "$target/${file%/*}/.print-pagination-restore-XXXXXX") &&
      cp -a -- "$backup/original/$file" "$temp" &&
      mv -T -- "$temp" "$target/$file" || restored=1
  done
  for temp in "${staged[@]}"; do rm -f -- "$temp"; done
  printf 'Print styles stopped. Backup: %s. Restore error: %s\n' "$backup" "$restored" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  [[ -f "$target/$file" && ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  staged[$index]=$(mktemp "$target/${file%/*}/.print-pagination-XXXXXX")
  install -d -m 0700 "$backup/original/${file%/*}"
  cp -a -- "$target/$file" "$backup/original/$file"
  cp -a -- "$target/$file" "${staged[$index]}"
  cat "$release/$file" > "${staged[$index]}"
done
for index in "${!files[@]}"; do
  mv -T -- "${staged[$index]}" "$target/${files[$index]}"
  replaced+=("${files[$index]}")
done
for file in "${files[@]}"; do
  cmp "$target/$file" "$release/$file"
  asset="${file##*/}"
  version=$(stat -c '%Y-%s' "$target/$file")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/$file"
  printf 'Verified %s\n' "$asset"
done
origin health
trap - ERR
printf '\nPrint styles published. Backup: %s\n' "$backup"
