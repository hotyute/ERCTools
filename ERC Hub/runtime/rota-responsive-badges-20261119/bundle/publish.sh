#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly assets=/var/www/erc/public/assets
readonly release=$1
readonly -a names=(app.css rota.js)
[[ $(realpath "$release") == "$release" && $(stat -c '%U:%G %a' "$release") == 'root:root 700' ]]
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9

hash() { sha256sum -- "$1" | cut -d ' ' -f 1; }
origin() { curl --fail --silent --show-error --max-time 12 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
(cd "$assets" && sha256sum --check --strict "$release/OLD.SHA256")
for name in "${names[@]}"; do
    [[ -f "$assets/$name" && ! -L "$assets/$name" && $(realpath "$assets/$name") == "$assets/$name" ]]
done
origin health >/dev/null
install -d -m 0700 "$release/original"
(cd "$assets" && cp -a -- "${names[@]}" "$release/original/")

temporary=''
changed=()
replace() {
    local name=$1 input=$2
    temporary=$(mktemp "$assets/.rota-responsive-badges.XXXXXXXX")
    cp -a -- "$assets/$name" "$temporary"
    cat -- "$input" > "$temporary"
    mv -T -- "$temporary" "$assets/$name"
    temporary=''
}
rollback() {
    local status=$?
    trap - ERR
    set +e
    if [[ -n "$temporary" ]]; then rm -f -- "$temporary"; fi
    for ((index=${#changed[@]} - 1; index >= 0; index--)); do
        local name="${changed[index]}"
        replace "$name" "$release/original/$name"
    done
    printf 'Rota badge publication stopped. Backup %s\n' "$release/original" >&2
    exit "$status"
}
trap rollback ERR
for name in "${names[@]}"; do
    changed+=("$name")
    replace "$name" "$release/$name"
    [[ $(hash "$assets/$name") == "$(hash "$release/$name")" ]]
    version=$(stat -c '%Y-%s' "$assets/$name")
    [[ $(origin "assets/$name?v=$version" | sha256sum | cut -d ' ' -f 1) == "$(hash "$release/$name")" ]]
done
origin health >/dev/null
trap - ERR
printf 'Responsive Rota badges published. Backup %s\n' "$release/original"
