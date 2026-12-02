#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
[[ $1 =~ ^/tmp/erc-hours-peer-offset-[A-Za-z0-9]{10}$ ]]
[[ $2 =~ ^[a-f0-9]{64}$ && $3 =~ ^[a-f0-9]{64}$ ]]
readonly upload="$1" release_hash="$2" base_hash="$3" target=/var/www/erc
readonly -a files=(public/assets/site-settings.js public/assets/hours-tracker.js src/PortalSettingsRepository.php src/HoursTrackerRepository.php src/bootstrap.php views/site-settings.php public/index.php)
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }

for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/hours-peer-offset-20261130-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
for name in release.tar base.sha256; do install -m 0600 "$upload/$name" "$backup/$name"; done
(cd "$backup"; printf '%s  %s\n' "$release_hash" release.tar "$base_hash" base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release" -- "${files[@]}"
for file in "${files[@]}"; do
  [[ -f "$release/$file" && ! -L "$release/$file" ]]
  if [[ "$file" == *.php ]]; then php -l "$release/$file"; fi
done

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restored=0
  for file in "${replaced[@]}"; do
    temp=$(mktemp "$target/${file%/*}/.hours-peer-offset-restore-XXXXXX") &&
      cp -a -- "$backup/original/$file" "$temp" &&
      mv -T -- "$temp" "$target/$file" || restored=1
  done
  for temp in "${staged[@]}"; do rm -f -- "$temp"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restored=1; fi
  printf 'Hours Tracker release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restored" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  [[ -f "$target/$file" && ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  staged[$index]=$(mktemp "$target/${file%/*}/.hours-peer-offset-XXXXXX")
  install -d -m 0700 "$backup/original/${file%/*}"
  cp -a -- "$target/$file" "$backup/original/$file"
  cp -a -- "$target/$file" "${staged[$index]}"
  cat "$release/$file" > "${staged[$index]}"
done
for index in "${!files[@]}"; do
  mv -T -- "${staged[$index]}" "$target/${files[$index]}"
  replaced+=("${files[$index]}")
done
systemctl reload php8.5-fpm.service
for file in "${files[@]}"; do
  cmp "$target/$file" "$release/$file"
  if [[ "$file" != public/assets/* ]]; then continue; fi
  asset="${file##*/}"
  version=$(stat -c '%Y-%s' "$target/$file")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/$file"
  printf 'Verified %s\n' "$asset"
done
origin health
trap - ERR
printf '\nHours Tracker peer offsets published. Backup: %s\n' "$backup"
