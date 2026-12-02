#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
[[ $1 =~ ^/tmp/erc-brew-ledger-tab-[A-Za-z0-9]{10}$ ]]
[[ $2 =~ ^[a-f0-9]{64}$ && $3 =~ ^[a-f0-9]{64}$ ]]
readonly upload="$1" release_hash="$2" base_hash="$3"
readonly target=/var/www/erc
readonly -a files=(public/assets/app.css public/assets/brew-fund.js views/brew-fund.php public/index.php)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/brew-ledger-tab-20261126-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
for name in release.tar base.sha256; do
  install -m 0600 "$upload/$name" "$backup/$name"
done
(cd "$backup"; printf '%s  %s\n' "$release_hash" release.tar "$base_hash" base.sha256 | sha256sum -c --strict -)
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
    recovery=$(mktemp "$target/${file%/*}/.brew-ledger-restore-XXXXXX") &&
      cp -a -- "$backup/original/$file" "$recovery" &&
      mv -T -- "$recovery" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then
    systemctl reload php8.5-fpm.service || restore_failed=1
  fi
  printf 'Brew Fund ledger tab release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.brew-ledger-tab-XXXXXX")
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
for asset in app.css brew-fund.js; do
  version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/public/assets/$asset"
done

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
    $class = static fn (string $name): string => 'contains(concat(" ",normalize-space(@class)," "), " ' . $name . ' ")';
    $selected = $xpath->query('//nav[' . $class('brew-view-tabs') . ']/a[@aria-current="page"]');
    if ($selected->length !== 1 || trim($selected->item(0)->textContent) !== $label
        || $xpath->query('//*[@data-brew-activity-month]')->length !== 1
        || $xpath->query('//section[' . $class('brew-ledger-panel') . ']')->length !== (int) ($view === 'ledger')
        || $xpath->query('//section[' . $class('brew-tracker-panel') . ']')->length !== (int) ($view === 'overview')) {
        throw new RuntimeException('Brew Fund rendered the wrong panels or month controls.');
    }
}
echo "Overview and Monthly Activity Ledger rendered against live records.\n";
PHP
origin health
trap - ERR
printf '\nBrew Fund ledger tab published. Backup: %s\n' "$backup"
