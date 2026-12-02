#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/tmp/erc-yearly-reminders-20261120-00kE3IGhQo'
readonly target=/var/www/erc
readonly app_config=/etc/erc-hub/config.php
readonly -a files=(src/CustomNotificationRepository.php views/admin-reminders.php public/assets/admin-reminders.js)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
for name in release.tar base.sha256; do
  [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/yearly-reminders-20261120-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/release.tar" "$backup/release.tar"
install -m 0600 "$upload/base.sha256" "$backup/base.sha256"
(cd "$backup"; printf '%s  %s\n' '4900f97637c908e0903a00519687d90532028f14d2906f382abe706007da2218' release.tar 'b6851adb50f0758f1829b613fb9424a36021ddbdf44d5b586f42f997aeb94b0c' base.sha256 | sha256sum -c --strict -)
(cd "$target"; sha256sum -c --strict "$backup/base.sha256")
origin health >/dev/null
php-fpm8.5 -t
tar -xf "$backup/release.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
  [[ -f "$target/$file" && ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
  if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file"; fi
done

declare -a staged=() replaced=()
rollback() {
  status=$?
  trap - ERR
  set +e
  restore_failed=0
  for file in "${replaced[@]}"; do
    restore=$(mktemp "$target/${file%/*}/.yearly-reminders-restore-XXXXXX") &&
      cp -a "$backup/original/$file" "$restore" &&
      mv -T "$restore" "$target/$file" || restore_failed=1
  done
  for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
  if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
  printf 'Yearly Reminders release stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
  exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
  file="${files[$index]}"
  staged[$index]=$(mktemp "$target/${file%/*}/.yearly-reminders-XXXXXX")
  install -d -m 0700 "$backup/original/${file%/*}"
  cp -a "$target/$file" "$backup/original/$file"
  cp -a "$target/$file" "${staged[$index]}"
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
require 'src/NotificationRepository.php';
require 'src/CustomNotificationRepository.php';
$config = require '/etc/erc-hub/config.php';
$db = (new ERCHub\Database($config['database']))->pdo();
$db->query('SELECT frequency FROM hub_custom_notification_schedules LIMIT 0');
$utc = new DateTimeZone('UTC');
$local = new DateTimeZone((string) $config['app']['timezone']);
$repo = new ERCHub\CustomNotificationRepository($db, new ERCHub\NotificationRepository($db), $local);
$next = (new ReflectionMethod($repo, 'nextOccurrence'))->invoke($repo,
    new DateTimeImmutable('2024-02-29 09:30', $local), '2025-02-28', 'yearly', 1,
    new DateTimeImmutable('2024-02-29 15:30', $utc));
if ($next !== (new DateTimeImmutable('2025-02-28 09:30', $local))->setTimezone($utc)->format('Y-m-d H:i:s')) {
    throw new RuntimeException('The installed scheduler did not handle a yearly missing date.');
}
echo "Installed yearly reminder scheduling verified.\n";
PHP
)
for file in "${files[@]}"; do cmp "$target/$file" "$release/$file"; done
asset=admin-reminders.js
version=$(stat -c '%Y-%s' "$target/public/assets/$asset")
origin "assets/$asset?v=$version" > "$backup/served-$asset"
cmp "$backup/served-$asset" "$release/public/assets/$asset"
origin health
trap - ERR
printf '\nYearly Reminders published. Backup: %s\n' "$backup"
