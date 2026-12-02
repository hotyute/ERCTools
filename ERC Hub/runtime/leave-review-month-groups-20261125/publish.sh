#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-leave-review-month-groups-X60cMvhYnC'
readonly target=/var/www/erc
readonly -a files=(src/LeaveRepository.php public/assets/app.css views/admin.php)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/leave-review-month-groups-20261125-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
for name in release.tar base.sha256; do
  install -m 0600 "$upload/$name" "$backup/$name"
done
(cd "$backup"; printf '%s  %s\n' '581ae221f1708e6e5950c09fefb18314bfadee6f8a9ff736694bbcd65577632f' release.tar '7973698a0107bb20dbf0700f2a46dfe6d09164ee4d4f969cde5fd5c9f5aecb76' base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
for file in "${files[@]}"; do
  [[ -f "$target/$file" && ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
done
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  [[ -f "$release/$file" && ! -L "$release/$file" ]]
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for ((index = ${#replaced[@]} - 1; index >= 0; index--)); do
    file="${replaced[$index]}"
    recovery=$(mktemp "$target/${file%/*}/.leave-review-month-groups-restore-XXXXXX") &&
      cp -a -- "$backup/original/$file" "$recovery" &&
      mv -T -- "$recovery" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Leave Review month groups release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.leave-review-month-groups-XXXXXX")
  install -d -m 0700 "$backup/original/${file%/*}"
  cp -a -- "$target/$file" "$backup/original/$file"
  cp -a -- "$target/$file" "${staged[$index]}"
  cat "$release/$file" > "${staged[$index]}"
done
for index in "${!files[@]}"; do
  replaced+=("${files[$index]}")
  mv -T -- "${staged[$index]}" "$target/${files[$index]}"
done
systemctl reload php8.5-fpm.service
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
for asset in app.css; do
  version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/public/assets/$asset"
done
origin health
trap - ERR
printf '\nLeave Review month groups published. Backup: %s\n' "$backup"
