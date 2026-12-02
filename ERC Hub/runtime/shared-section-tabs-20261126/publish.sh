#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
[[ $1 =~ ^/tmp/erc-section-tabs-[A-Za-z0-9]{10}$ ]]
[[ $2 =~ ^[a-f0-9]{64}$ && $3 =~ ^[a-f0-9]{64}$ ]]
readonly upload="$1" release_hash="$2" base_hash="$3"
readonly target=/var/www/erc
readonly partial=views/_section-tabs.php
readonly -a files=("$partial" public/assets/app.css views/brew-fund.php)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }

for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/shared-section-tabs-20261126-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
for name in release.tar base.sha256; do
  install -m 0600 "$upload/$name" "$backup/$name"
done
(cd "$backup"; printf '%s  %s\n' "$release_hash" release.tar "$base_hash" base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
[[ ! -e "$target/$partial" && ! -L "$target/$partial" ]]
for file in "${files[@]}"; do
  [[ $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if [[ "$file" != "$partial" ]]; then
    [[ -f "$target/$file" && ! -L "$target/$file" ]]
  fi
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
    if [[ "$file" == "$partial" ]]; then
      rm -f -- "$target/$file" || restore_failed=1
      continue
    fi
    recovery=$(mktemp "$target/${file%/*}/.section-tabs-restore-XXXXXX") &&
      cp -a -- "$backup/original/$file" "$recovery" &&
      mv -T -- "$recovery" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then
    systemctl reload php8.5-fpm.service || restore_failed=1
  fi
  printf 'Shared section tabs release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.section-tabs-XXXXXX")
  if [[ "$file" == "$partial" ]]; then
    cp -a -- "$target/views/brew-fund.php" "${staged[$index]}"
  else
    install -d -m 0700 "$backup/original/${file%/*}"
    cp -a -- "$target/$file" "$backup/original/$file"
    cp -a -- "$target/$file" "${staged[$index]}"
  fi
  cat "$release/$file" > "${staged[$index]}"
done
for index in "${!files[@]}"; do
  replaced+=("${files[$index]}")
  mv -T -- "${staged[$index]}" "$target/${files[$index]}"
done
systemctl reload php8.5-fpm.service
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
version=$(stat -c '%Y-%s' "$target/public/assets/app.css")
origin "assets/app.css?v=$version" > "$backup/served-app.css"
cmp "$backup/served-app.css" "$release/public/assets/app.css"

runuser -u www-data -- env ERC_HUB_CONFIG=/etc/erc-hub/config.php php <<'PHP'
<?php
require '/var/www/erc/src/bootstrap.php';
$brewFundData = hub_brew_fund()->overview(['id' => 0, 'position' => 'ERC', 'username' => '']);
$brewFundData['settings'] = hub_portal_settings()->brewFundSettings();
$brewTrackerColours = hub_colour_profiles()->siteProfile('countries')['colours'];
$render = static function (string $brewTab) use ($brewFundData, $brewTrackerColours): string {
    ob_start();
    require '/var/www/erc/views/brew-fund.php';
    return ob_get_clean();
};
foreach (['overview' => 'Overview', 'ledger' => 'Monthly Activity Ledger'] as $view => $label) {
    $dom = new DOMDocument();
    if (!$dom->loadHTML($render($view), LIBXML_NOERROR | LIBXML_NOWARNING)) {
        throw new RuntimeException('Brew Fund failed to render.');
    }
    $xpath = new DOMXPath($dom);
    $tabs = '//nav[@class="section-tabs"][@aria-label="Brew Fund sections"]';
    $current = $xpath->query($tabs . '/a[@aria-current="page"]');
    if ($xpath->query($tabs . '/a')->length !== 2 || $current->length !== 1 || trim($current->item(0)->textContent) !== $label) {
        throw new RuntimeException('Brew Fund did not render the shared tabs with the selected page.');
    }
}
echo "Shared tabs rendered correctly on both Brew Fund pages.\n";
PHP
origin health
trap - ERR
printf '\nShared section tabs published. Backup: %s\n' "$backup"
