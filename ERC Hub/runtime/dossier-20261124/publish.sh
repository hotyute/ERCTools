#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-dossier-20261124-GWP18rrvHs'
readonly target=/var/www/erc
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly migration=database/migrations/20261124-dossier.sql
readonly verifier=runtime/dossier-20261124/verify-native.php
readonly -a files=(src/DossierRepository.php src/DossierRoutes.php views/dossier.php public/assets/dossier.css public/assets/dossier.js database/migrations/20261124-dossier.sql src/bootstrap.php src/PermissionRepository.php src/ObserverAccess.php src/SiteEditorRepository.php src/HubIcon.php views/layout.php views/site-settings.php database/schema.sql public/index.php)
readonly -a new_files=(src/DossierRepository.php src/DossierRoutes.php views/dossier.php public/assets/dossier.css public/assets/dossier.js database/migrations/20261124-dossier.sql)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
is_new() { local item; for item in "${new_files[@]}"; do [[ "$1" == "$item" ]] && return 0; done; return 1; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/dossier-20261124-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
(cd "$backup"; printf '%s  %s\n' '527e8f93801e1bc6096d6fbfb5ac32fa5f54be573e1907a2dbf279dcfdcc1fa7' release.tar 'ce981378b4042184ac97e5141f33a1de68b1fef50f00889e2e853a07333a24a1' base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
for file in "${files[@]}"; do
  [[ ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if is_new "$file"; then [[ ! -e "$target/$file" ]]; else [[ -f "$target/$file" ]]; fi
done
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}" "$verifier"; do
  [[ -f "$release/$file" && ! -L "$release/$file" ]]
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done
/usr/bin/php -d zend.exception_ignore_args=1 "$release/$verifier" sandbox "$release" "$target" "$admin_config"
if [[ "${1:-}" == '--preflight' ]]; then
  printf 'Dossier release preflight passed. Staged at %s.\n' "$backup"
  exit 0
fi

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for ((index = ${#replaced[@]} - 1; index >= 0; index--)); do
    file="${replaced[$index]}"
    if is_new "$file"; then
      if [[ -f "$target/$file" ]]; then mv -T -- "$target/$file" "$backup/installed-${file##*/}" || restore_failed=1; fi
    else
      restore=$(mktemp "$target/${file%/*}/.dossier-restore-XXXXXX") &&
        cp -a -- "$backup/original/$file" "$restore" &&
        mv -T -- "$restore" "$target/$file" || restore_failed=1
    fi
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Dossier release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR

for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.dossier-release-XXXXXX")
  if is_new "$file"; then
    mode=0640
    if [[ "$file" == public/* ]]; then mode=0644; fi
    install -o root -g www-data -m "$mode" "$release/$file" "${staged[$index]}"
  else
    install -d -m 0700 "$backup/original/${file%/*}"
    cp -a -- "$target/$file" "$backup/original/$file"
    cp -a -- "$target/$file" "${staged[$index]}"
    cat "$release/$file" > "${staged[$index]}"
  fi
done
{ printf '%s\n' 'SET SESSION lock_wait_timeout = 15;'; cat "$release/$migration"; } > "$backup/migration.sql"
/usr/bin/php -d zend.exception_ignore_args=1 "$target/deploy/server/apply-schema.php" "$admin_config" "$backup/migration.sql" "$backup/database.sql"
[[ -s "$backup/database.sql" ]]
for index in "${!files[@]}"; do
  replaced+=("${files[$index]}")
  mv -T -- "${staged[$index]}" "$target/${files[$index]}"
done
systemctl reload php8.5-fpm.service
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
for asset in dossier.css dossier.js; do
  version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/public/assets/$asset"
done
/usr/bin/php -d zend.exception_ignore_args=1 "$release/$verifier" installed "$release" "$target" "$admin_config"
origin health
trap - ERR
printf '\nDossier published. Backup: %s\n' "$backup"
