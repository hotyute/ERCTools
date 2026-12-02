#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
[[ $1 =~ ^/tmp/erc-countries-tabs-[A-Za-z0-9]{10}$ ]]
[[ $2 =~ ^[a-f0-9]{64}$ && $3 =~ ^[a-f0-9]{64}$ ]]
readonly upload="$1" release_hash="$2" base_hash="$3"
readonly target=/var/www/erc
readonly -a files=(public/assets/app.css public/assets/app.js public/assets/countries.css public/assets/countries.js views/_section-tabs.php views/countries.php)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/countries-shared-tabs-20261126-XXXXXX)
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
    recovery=$(mktemp "$target/${file%/*}/.countries-tabs-restore-XXXXXX") &&
      cp -a -- "$backup/original/$file" "$recovery" &&
      mv -T -- "$recovery" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then
    systemctl reload php8.5-fpm.service || restore_failed=1
  fi
  printf 'Countries shared tabs release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.countries-tabs-XXXXXX")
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
for asset in app.css app.js countries.css countries.js; do
  version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
  origin "assets/$asset?v=$version" > "$backup/served-$asset"
  cmp "$backup/served-$asset" "$release/public/assets/$asset"
done

runuser -u www-data -- env ERC_HUB_CONFIG=/etc/erc-hub/config.php php <<'PHP'
<?php
require '/var/www/erc/src/bootstrap.php';
$render = static function (array $user, string $countryView, bool $canManage): string {
    $countryData = ['manage' => $canManage && $countryView !== 'all', 'can_manage' => $canManage];
    ob_start();
    require '/var/www/erc/views/countries.php';
    return ob_get_clean();
};
foreach ([
    [['id' => 1, 'position' => 'Administrator'], 'manage', true],
    [['id' => 1, 'position' => 'Administrator'], 'staff', true],
    [['id' => 2, 'position' => 'ERC'], 'all', false],
    [['id' => 3, 'position' => 'Observer', 'observer_modules' => ['countries']], 'mine', false],
] as [$actor, $view, $manage]) {
    $dom = new DOMDocument();
    if (!$dom->loadHTML($render($actor, $view, $manage), LIBXML_NOERROR | LIBXML_NOWARNING)) {
        throw new RuntimeException('Countries failed to render.');
    }
    $xpath = new DOMXPath($dom);
    $rail = '//*[@class="section-tabs"]';
    $visibleList = $rail . '[@role="tablist"][not(@hidden)]';
    $current = $xpath->query($visibleList . '/button[@aria-selected="true"]');
    if ($current->length !== 1 || $current->item(0)->getAttribute('data-country-view') !== $view
        || $xpath->query($rail . '[@role="group"]')->length !== (int) $manage
        || $xpath->query($rail . '[@role="tablist"]/button')->length !== ($manage ? 5 : 2)) {
        throw new RuntimeException('Countries did not render the shared tabs with the expected views.');
    }
}
echo "Shared Countries tabs rendered for managers, staff and Observers.\n";
PHP
origin health
trap - ERR
printf '\nCountries shared tabs published. Backup: %s\n' "$backup"
