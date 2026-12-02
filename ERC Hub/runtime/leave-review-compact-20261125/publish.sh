#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-leave-review-compact-loiGSyN0j9'
readonly target=/var/www/erc
readonly -a files=(public/assets/app.css views/_leave-rota-preview.php views/admin.php)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/leave-review-compact-20261125-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
for name in release.tar base.sha256; do
  install -m 0600 "$upload/$name" "$backup/$name"
done
(cd "$backup"; printf '%s  %s\n' 'efb85e3cc5d07d64d531bdc27435991b51c53f8acbc33757405df7db5b81b4e3' release.tar 'e0f5a6bcb68758e0cfc0b69630f9c84f17c1aabaccdb2cadf91c524a2ebef430' base.sha256 | sha256sum -c --strict -)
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
    recovery=$(mktemp "$target/${file%/*}/.leave-review-compact-restore-XXXXXX") &&
      cp -a -- "$backup/original/$file" "$recovery" &&
      mv -T -- "$recovery" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Compact Leave Review cards release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.leave-review-compact-XXXXXX")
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
printf '\nCompact Leave Review cards published. Backup: %s\n' "$backup"
