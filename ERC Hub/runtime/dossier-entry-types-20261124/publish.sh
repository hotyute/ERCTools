#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-dossier-types-i3hr0yBIJs'
readonly target=/var/www/erc
readonly admin_config='/home/sam/Desktop/ERC Files/server/server_config.json'
readonly migration='database/migrations/20261124-dossier-entry-types-and-nesting.sql'
readonly verifier='runtime/dossier-entry-types-20261124/verify-native.php'
readonly -a files=(database/migrations/20261124-dossier-entry-types-and-nesting.sql database/schema.sql public/assets/dossier.css public/assets/dossier.js src/DossierRepository.php src/DossierRoutes.php src/PermissionRepository.php views/dossier.php public/index.php)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/dossier-entry-types-20261124-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
(cd "$backup"; printf '%s  %s\n' '44ad3b75d3ed4bd2f940602f99b8ef50333a65bd4a3c7e2c34f06de5d44246b6' release.tar 'da2120cee88b2e256e84d4073fdb704adea9ad096a35da2ac5ba803dc8f8e3f3' base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
for file in "${files[@]}"; do
  [[ ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if [[ "$file" == "$migration" ]]; then [[ ! -e "$target/$file" ]]; else [[ -f "$target/$file" ]]; fi
done
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}" "$verifier"; do
  [[ -f "$release/$file" && ! -L "$release/$file" ]]
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done

if [[ "${1:-}" == '--preflight' ]]; then
  sandbox=$(mktemp -d /tmp/erc-dossier-mdb-XXXXXXXXXX)
  [[ "$sandbox" =~ ^/tmp/erc-dossier-mdb-[A-Za-z0-9]{10}$ && "$(realpath "$sandbox")" == "$sandbox" ]]
  socket="$sandbox/dossier.sock"
  daemon=''
  cleanup_sandbox() {
    if [[ -n "$daemon" ]]; then
      timeout 10s mariadb-admin --no-defaults --socket="$socket" -u root shutdown >/dev/null 2>&1 || kill "$daemon" 2>/dev/null || true
      wait "$daemon" 2>/dev/null || true
    fi
    rm -rf --one-file-system -- "$sandbox"
  }
  trap cleanup_sandbox EXIT
  chown mysql:mysql "$sandbox"
  install -d -m 0700 -o mysql -g mysql "$sandbox/data"
  if ! runuser -u mysql -- mariadb-install-db --no-defaults --datadir="$sandbox/data" --skip-test-db --auth-root-authentication-method=normal > "$backup/sandbox-install.log" 2>&1; then
    head -n 20 "$backup/sandbox-install.log" >&2
    exit 1
  fi
  runuser -u mysql -- /usr/sbin/mariadbd --no-defaults --datadir="$sandbox/data" --socket="$socket" --pid-file="$sandbox/dossier.pid" \
    --skip-networking --innodb-buffer-pool-size=32M --log-error="$sandbox/error.log" 9>&- &
  daemon=$!
  for attempt in {1..30}; do
    if mariadb-admin --no-defaults --socket="$socket" -u root ping >/dev/null 2>&1; then break; fi
    sleep .2
  done
  if ! mariadb-admin --no-defaults --socket="$socket" -u root ping >/dev/null 2>&1; then
    cat "$sandbox/error.log" >&2
    exit 1
  fi
  /usr/bin/php -d zend.exception_ignore_args=1 "$release/$verifier" sandbox "$release" "$target" "$socket"
  printf 'Dossier upgrade preflight passed. Staged at %s.\n' "$backup"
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
    if [[ "$file" == "$migration" ]]; then
      if [[ -f "$target/$file" ]]; then mv -T -- "$target/$file" "$backup/installed-${file##*/}" || restore_failed=1; fi
    else
      restore=$(mktemp "$target/${file%/*}/.dossier-types-restore-XXXXXX") &&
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
  staged[$index]=$(mktemp "$target/${file%/*}/.dossier-types-XXXXXX")
  if [[ "$file" == "$migration" ]]; then
    install -o root -g www-data -m 0640 "$release/$file" "${staged[$index]}"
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
/usr/bin/php -d zend.exception_ignore_args=1 "$release/$verifier" installed "$release" "$target"
origin health
trap - ERR
printf '\nDossier entry types and nested entries published. Backup: %s\n' "$backup"
