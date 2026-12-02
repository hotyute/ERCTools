#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-daily-tasks-skip-20261123-UGCD7op95I'
readonly target=/var/www/erc
readonly -a files=(public/assets/daily-task-skip.png public/assets/daily-tasks.css public/assets/daily-tasks.js)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/daily-tasks-skip-20261123-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
(cd "$backup"; printf '%s  %s\n' '15629c1c51def1ca8dc5e89a4b0455c595c61e46329ec062af6251fc0228a72a' release.tar '3798b2491734f5722eb503609469cec561809f48f5ea9a89a24d8ac84b19708a' base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
for file in "${files[@]}"; do
  [[ $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if [[ "$file" == public/assets/daily-task-skip.png ]]; then
    [[ ! -e "$target/$file" && ! -L "$target/$file" ]]
  else
    [[ -f "$target/$file" && ! -L "$target/$file" ]]
  fi
done
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    if [[ "$file" == public/assets/daily-task-skip.png ]]; then
      rm -f -- "$target/$file" || restore_failed=1
    else
      restore=$(mktemp "$target/${file%/*}/.daily-tasks-skip-restore-XXXXXX") &&
        cp -a "$backup/original/$file" "$restore" &&
        mv -T "$restore" "$target/$file" || restore_failed=1
    fi
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Daily Tasks Skip icon release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.daily-tasks-skip-XXXXXX")
  if [[ "$file" == public/assets/daily-task-skip.png ]]; then
    install -m 0644 "$release/$file" "${staged[$index]}"
  else
    install -d -m 0700 "$backup/original/${file%/*}"
    cp -a "$target/$file" "$backup/original/$file"
    cp -a "$target/$file" "${staged[$index]}"
    cat "$release/$file" > "${staged[$index]}"
  fi
done
for index in "${!files[@]}"; do
  replaced+=("${files[$index]}")
  mv -T "${staged[$index]}" "$target/${files[$index]}"
done
systemctl reload php8.5-fpm.service
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
for asset in daily-task-skip.png daily-tasks.css daily-tasks.js; do
  version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/public/assets/$asset"
done
origin health
trap - ERR
printf '\nDaily Tasks Skip icon published. Backup: %s\n' "$backup"
