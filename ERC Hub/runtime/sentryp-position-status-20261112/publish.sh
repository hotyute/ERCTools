#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly app=/var/www/erc
readonly upload='/home/sam/.erc-hub-upload/sentryp-position-ab026b672b7847c18efde17b50bd25bc'
readonly targets=(src/SenTrypTrackingStatus.php src/SenTrypTrackerRepository.php public/index.php public/assets/sentryp-tracker.css public/assets/sentryp-tracker.js)

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
file_hash() { sha256sum -- "$1" | cut -d ' ' -f 1; }

for file in "${targets[@]}" NEW.SHA256 OLD.SHA256; do
  [[ -f "$upload/$file" && ! -L "$upload/$file" && $(stat -c %U "$upload/$file") == sam ]]
done
stage=$(mktemp -d /var/tmp/erc-sentryp-position-stage-XXXXXX)
for file in "${targets[@]}" NEW.SHA256 OLD.SHA256; do install -D -m 0600 -- "$upload/$file" "$stage/$file"; done
[[ $(file_hash "$stage/NEW.SHA256") == 'dab6290231bfe0f994f200365de05bed7ece03b2341a17ef5abf1550947930a1' ]]
[[ $(file_hash "$stage/OLD.SHA256") == '61cf5ae4352a3ae14d995a49a813275b6f74b119ac4c66e3df0f9f8b4b2ec67b' ]]
(cd "$stage"; sha256sum --check --strict NEW.SHA256)
(cd "$app"; sha256sum --check --strict "$stage/OLD.SHA256")
[[ ! -e "$app/${targets[0]}" && ! -L "$app/${targets[0]}" ]]
for file in "${targets[@]:1}"; do [[ -f "$app/$file" && ! -L "$app/$file" ]]; done
for file in "${targets[@]:0:3}"; do /usr/bin/php -l "$stage/$file"; done
origin health >/dev/null

backup=$(mktemp -d /var/backups/erc-hub/patches/sentryp-position-status-20261112-XXXXXX)
(cd "$app"; cp -a --parents -- "${targets[@]:1}" "$backup")
changed=()
temporary=''
rollback() {
  status=$?
  trap - ERR
  set +e
  if [[ -n "$temporary" ]]; then rm -f -- "$temporary"; fi
  for ((i=${#changed[@]}-1; i>=0; i--)); do
    file="${changed[i]}"
    if [[ "$file" == "${targets[0]}" ]]; then
      rm -f -- "$app/$file"
    else
      restore=$(mktemp "$app/${file%/*}/.sentryp-rollback-XXXXXX")
      cp -a "$backup/$file" "$restore" && mv -T "$restore" "$app/$file"
    fi
  done
  printf 'SenTryp tracking publication stopped. Backup: %s\n' "$backup" >&2
  exit "$status"
}
trap rollback ERR
install_file() {
  local file=$1
  temporary=$(mktemp "$app/${file%/*}/.sentryp-publish-XXXXXX")
  if [[ "$file" == "${targets[0]}" ]]; then
    install -m 0640 -o root -g www-data "$stage/$file" "$temporary"
  else
    cp -a "$app/$file" "$temporary"
    cat "$stage/$file" > "$temporary"
  fi
  [[ $(file_hash "$temporary") == "$(file_hash "$stage/$file")" ]]
  mv -T "$temporary" "$app/$file"
  changed+=("$file")
  temporary=''
}

install_file "${targets[0]}"
runuser -u www-data -- /usr/bin/php <<'PHP'
<?php
require '/var/www/erc/src/SenTrypTrackingStatus.php';
$rows = json_decode(file_get_contents('/var/www/erc/database/imports/sentryp-tracker-2026.json'), true)['rows'];
$direct = array_values(array_filter($rows, static fn($row) => str_contains($row['tracking_url'], '/trip/')));
$shared = array_values(array_filter($rows, static fn($row) => !empty($row['warnings']) && str_contains($row['tracking_url'], '/track/')));
$cache = sys_get_temp_dir() . '/erc-sentryp-release-check-' . bin2hex(random_bytes(6));
$source = new ERCHub\SenTrypTrackingStatus($cache);
$withPosition = false;
$noData = false;
try {
    foreach (array_merge(array_slice($direct, 0, 1), array_slice($shared, 0, 3)) as $row) {
        $result = $source->status($row['tracking_url'], false);
        $withPosition = $withPosition || ($result['state'] === 'available' && $result['last_position_at'] !== null);
        $noData = $noData || $result['state'] === 'no_data';
        if ($withPosition && $noData) break;
    }
} finally {
    foreach (glob($cache . '/*.json') ?: [] as $path) unlink($path);
    if (is_dir($cache)) rmdir($cache);
}
if (!$withPosition || !$noData) exit(1);
echo "Live SenTryp replies verified as the Hub worker: a real position time and a trip with no positions.\n";
PHP

for file in "${targets[@]:1}"; do install_file "$file"; done
sleep 3
origin health
[[ $(curl --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 -o /dev/null -w '%{http_code}' 'https://erchub.co.uk/api/sentryp-tracker/1/tracking-status') == 401 ]]
for file in "${targets[@]:3}"; do
  version=$(stat -c '%Y-%s' "$app/$file")
  [[ $(origin "${file#public/}?v=$version" | sha256sum | cut -d ' ' -f 1) == "$(file_hash "$stage/$file")" ]]
done
trap - ERR
printf '\nSenTryp position status published. Backup: %s\n' "$backup"
