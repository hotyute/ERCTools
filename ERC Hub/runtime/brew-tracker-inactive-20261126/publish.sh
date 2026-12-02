#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
[[ $1 =~ ^/tmp/erc-brew-tracker-[A-Za-z0-9]{10}$ ]]
[[ $2 =~ ^[a-f0-9]{64}$ && $3 =~ ^[a-f0-9]{64}$ ]]
readonly upload="$1" release_hash="$2" base_hash="$3"
readonly target=/var/www/erc
readonly partial=views/_brew-contribution-grid.php
readonly -a files=("$partial" public/assets/app.css views/brew-fund.php public/index.php)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }

for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/brew-tracker-inactive-20261126-XXXXXX)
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
    recovery=$(mktemp "$target/${file%/*}/.brew-tracker-restore-XXXXXX") &&
      cp -a -- "$backup/original/$file" "$recovery" &&
      mv -T -- "$recovery" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then
    systemctl reload php8.5-fpm.service || restore_failed=1
  fi
  printf 'Brew Fund release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.brew-tracker-XXXXXX")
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
$inactive = count(array_filter($brewFundData['members'], static fn (array $member): bool => !$member['active']));
$active = count($brewFundData['members']) - $inactive;
ob_start();
include '/var/www/erc/views/brew-fund.php';
$markup = ob_get_clean();
$dom = new DOMDocument();
if (!$dom->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING)) {
    throw new RuntimeException('The rendered Brew Fund markup could not be parsed.');
}
$xpath = new DOMXPath($dom);
$rowClass = 'contains(concat(" ",normalize-space(@class)," "), " brew-tracker-person ")';
foreach (['active' => $active, 'inactive' => $inactive] as $group => $count) {
    if ($xpath->query('//*[@data-live-key="brew-tracker-' . $group . '-grid"]//*[' . $rowClass . ']')->length !== $count) {
        throw new RuntimeException('The rendered Brew Fund group count is incorrect.');
    }
}
foreach (['paid' => 'green', 'partial' => 'yellow', 'overdue' => 'red'] as $status => $colour) {
    if (!str_contains($markup, '--brew-' . $status . '-bg:' . $brewTrackerColours[$colour])) {
        throw new RuntimeException('The Brew Fund tracker missed a Countries colour.');
    }
}
printf("Brew Fund rendered with %d active and %d inactive members and all three Countries colours.\n", $active, $inactive);
PHP
origin health
trap - ERR
printf '\nBrew Fund contribution tracker published. Backup: %s\n' "$backup"
