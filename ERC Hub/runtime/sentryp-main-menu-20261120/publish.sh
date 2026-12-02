#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-sentryp-main-menu-20261120-JoXvGkIcSP'
readonly target=/var/www/erc
readonly added=views/sentryp.php
readonly -a files=("$added" src/SiteEditorRepository.php views/layout.php views/site-settings.php public/index.php public/assets/site-editor.js)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/sentryp-main-menu-20261120-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
(cd "$backup"; printf '%s  %s\n' '96ca929847e9d36f2416ce9b00c216808c53ba78c56695ee3e0eacd9ee16a758' release.tar '86f12c5b7d2ce431a836b31294b4f5269813902abac74259085b1d58a65a2cae' base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
[[ ! -e "$target/$added" && ! -L "$target/$added" ]]
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  [[ $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  [[ "$file" == "$added" || ( -f "$target/$file" && ! -L "$target/$file" ) ]]
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    if [[ "$file" == "$added" ]]; then
      rm -f -- "$target/$file" || restore_failed=1
    else
      restore=$(mktemp "$target/${file%/*}/.sentryp-menu-restore-XXXXXX") &&
        cp -a "$backup/original/$file" "$restore" &&
        mv -T "$restore" "$target/$file" || restore_failed=1
    fi
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'SenTryp navigation release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.sentryp-main-menu-XXXXXX")
  if [[ "$file" == "$added" ]]; then
    cp -a "$target/views/tools.php" "${staged[$index]}"
  else
    install -d -m 0700 "$backup/original/${file%/*}"
    cp -a "$target/$file" "$backup/original/$file"
    cp -a "$target/$file" "${staged[$index]}"
  fi
  cat "$release/$file" > "${staged[$index]}"
done
for index in "${!files[@]}"; do
  replaced+=("${files[$index]}")
  mv -T "${staged[$index]}" "$target/${files[$index]}"
done
systemctl reload php8.5-fpm.service
(cd "$target"; /usr/bin/php <<'PHP'
<?php
require 'src/Database.php';
require 'src/SiteEditorRepository.php';
$config = require '/etc/erc-hub/config.php';
$repository = new ERCHub\SiteEditorRepository((new ERCHub\Database($config['database']))->pdo());
$navigation = $repository->navigation();
$tools = array_search('tools', $navigation['main'], true);
if ($tools === false || ($navigation['main'][$tools + 1] ?? null) !== 'sentryp'
    || $navigation['sentryp'] !== ['sentryp-tracker', 'sentryp-trip-data']
    || array_intersect($navigation['tools'], ['tools-sentryp', ...$navigation['sentryp']]) !== []) {
    throw new RuntimeException('SenTryp navigation did not migrate from the saved Tools configuration.');
}
$user = ['position' => 'ERC', 'disabled_modules' => ['sentryp_tracker']];
$visible = $repository->navigationModulesFor('sentryp', $user);
if (array_column($visible, 'id') !== ['sentryp-trip-data']) {
    throw new RuntimeException('SenTryp landing cards did not respect rank access.');
}
echo "Saved navigation and SenTryp rank access verified.\n";
PHP
)
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
asset=site-editor.js
version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
origin "assets/$asset?v=$version" > "$backup/served-$asset"
cmp "$backup/served-$asset" "$release/public/assets/$asset"
origin health
trap - ERR
printf '\nSenTryp main menu published. Backup: %s\n' "$backup"
