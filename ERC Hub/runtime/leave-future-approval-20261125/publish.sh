#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-future-leave-20261125-FMonUh6J6n'
readonly target=/var/www/erc
readonly -a files=(src/LeaveRepository.php public/assets/app.css public/assets/admin.js views/admin.php views/leave.php)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256 verify.php; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/leave-year-20261124-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
for name in release.tar base.sha256 verify.php; do
  install -m 0600 "$upload/$name" "$backup/$name"
done
(cd "$backup"; printf '%s  %s\n' 'e9dd8fe5ef1310a3c2e1efc2172dd0ed540f2d50a9fadcd34d53de8b1c56b2c2' release.tar 'a9effeb9de289c3d35e4be6ff2333aa7087735c013782736da98ec666e25b39b' base.sha256 'd031b1857163e371d8da3c2ec304d241205cb3900fb83aff19b82ae0c81fbda4' verify.php | sha256sum -c --strict -)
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
    recovery=$(mktemp "$target/${file%/*}/.leave-year-restore-XXXXXX") &&
      cp -a -- "$backup/original/$file" "$recovery" &&
      mv -T -- "$recovery" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Leave year release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.leave-year-XXXXXX")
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
for asset in app.css admin.js; do
  version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/public/assets/$asset"
done
/usr/bin/php -d zend.exception_ignore_args=1 "$backup/verify.php"
origin health
trap - ERR
printf '\nLeave year navigation published. Backup: %s\n' "$backup"
