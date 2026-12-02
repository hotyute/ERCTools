#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-rota-final-20261124-Koowr6w9eS'
readonly target=/var/www/erc
readonly -a files=(public/index.php src/SiteEditorRepository.php src/PortalSettingsRepository.php views/layout.php views/site-settings.php src/HubIcon.php public/assets/app.css public/assets/app.js deploy/server/validate-release.py)
readonly -a retired=(public/assets/admin-rota-lab.js views/admin-rota-lab.php)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { local path=$1; shift; curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "$@" "https://erchub.co.uk/$path"; }
for name in release.tar base.sha256 verify.php; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/rota-final-20261124-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
for name in release.tar base.sha256 verify.php; do
  install -m 0600 "$upload/$name" "$backup/$name"
done
(cd "$backup"; printf '%s  %s\n' '8336d9d79e9210b9431bd4ed67442f3eee8bf9a2eb6ba967506e011390dd842a' release.tar '4788c32cd4c3f4f7bd40b43eb2bc100c88a45c0fd6e221dc8de10f848ae63117' base.sha256 '5119f008b68f2901f06f5c2215e9c345782276ffac98a2f5fe5fd243df5dfa3c' verify.php | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
for file in "${files[@]}" "${retired[@]}"; do
  [[ -f "$target/$file" && ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
done
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  [[ -f "$release/$file" && ! -L "$release/$file" ]]
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done

declare -a staged=() changed=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${changed[@]}"; do
    restore=$(mktemp "$target/${file%/*}/.rota-final-restore-XXXXXX") &&
      cp -a "$backup/original/$file" "$restore" &&
      mv -T "$restore" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#changed[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Rota Playground release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.rota-final-XXXXXX")
  install -d -m 0700 "$backup/original/${file%/*}"
  cp -a "$target/$file" "$backup/original/$file"
  cp -a "$target/$file" "${staged[$index]}"
  cat "$release/$file" > "${staged[$index]}"
done
for index in "${!files[@]}"; do
  changed+=("${files[$index]}")
  mv -T "${staged[$index]}" "$target/${files[$index]}"
done
for file in "${retired[@]}"; do
  install -d -m 0700 "$backup/original/${file%/*}"
  mv -T "$target/$file" "$backup/original/$file"
  changed+=("$file")
done
systemctl reload php8.5-fpm.service
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
for file in "${retired[@]}"; do [[ ! -e "$target/$file" ]]; done
for asset in app.css app.js; do
  version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/public/assets/$asset"
done
redirect=$(origin 'admin/playground/rota-lab?month=2026-11' -o /dev/null -w '%{http_code} %{redirect_url}')
printf 'Rota Playground bookmark: %s\n' "$redirect"
[[ "$redirect" == '302 https://erchub.co.uk/rota?month=2026-11' ]]
/usr/bin/php -d zend.exception_ignore_args=1 "$backup/verify.php"
origin health
trap - ERR
printf '\nRota Playground retired. Backup: %s\n' "$backup"
