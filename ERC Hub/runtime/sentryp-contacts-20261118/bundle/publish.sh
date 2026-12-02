#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly app=/var/www/erc
readonly release=$1
readonly -a targets=(src/SenTrypTrackerRepository.php public/assets/sentryp-tracker.css public/assets/sentryp-tracker.js views/sentryp-tracker.php)
[[ $(realpath "$release") == "$release" && $(stat -c '%U:%G %a' "$release") == 'root:root 700' ]]

exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
file_hash() { sha256sum -- "$1" | cut -d ' ' -f 1; }
origin() { curl --fail --silent --show-error --max-time 12 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }

(cd "$app"; sha256sum --check --strict "$release/OLD.SHA256")
for file in "${targets[@]}"; do
    [[ -f "$app/$file" && ! -L "$app/$file" && $(realpath "$app/$file") == "$app/$file" ]]
done
/usr/bin/php -l "$release/SenTrypTrackerRepository.php"
/usr/bin/php -l "$release/sentryp-tracker.php"
origin health >/dev/null
# Confirm that the shared row editor is on the deployed Hub.
origin assets/app.js | /usr/bin/php -r 'exit(str_contains(stream_get_contents(STDIN), "function createLineEditor(") ? 0 : 1);'

install -d -m 0700 "$release/original"
(cd "$app"; cp -a --parents -- "${targets[@]}" "$release/original")
changed=()
temporary=''
replace() {
    local file=$1 source=$2
    temporary=$(mktemp "$app/${file%/*}/.sentryp-contacts.XXXXXXXX")
    cp -a -- "$app/$file" "$temporary"
    cat -- "$source" > "$temporary"
    mv -T -- "$temporary" "$app/$file"
    temporary=''
}
rollback() {
    local status=$?
    trap - ERR
    set +e
    if [[ -n "$temporary" ]]; then rm -f -- "$temporary"; fi
    for ((index=${#changed[@]} - 1; index >= 0; index--)); do
        local file="${changed[index]}"
        replace "$file" "$release/original/$file"
    done
    systemctl reload php8.5-fpm.service
    printf 'Tracker publication stopped. Backup %s\n' "$release/original" >&2
    exit "$status"
}
trap rollback ERR

for file in "${targets[@]:0:3}"; do
    replace "$file" "$release/${file##*/}"
    changed+=("$file")
    [[ $(file_hash "$app/$file") == "$(file_hash "$release/${file##*/}")" ]]
done
for file in "${targets[@]:1:2}"; do
    version=$(stat -c '%Y-%s' "$app/$file")
    [[ $(origin "${file#public/}?v=$version" | sha256sum | cut -d ' ' -f 1) == "$(file_hash "$release/${file##*/}")" ]]
done
file="${targets[3]}"
replace "$file" "$release/${file##*/}"
changed+=("$file")
[[ $(file_hash "$app/$file") == "$(file_hash "$release/${file##*/}")" ]]
systemctl reload php8.5-fpm.service
systemctl is-active --quiet php8.5-fpm.service
origin health >/dev/null
trap - ERR
printf 'SenTryp trip contact editor published. Backup %s\n' "$release/original"
