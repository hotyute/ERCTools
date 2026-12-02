#!/bin/bash
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]]
readonly upload='/home/sam/.erc-hub-upload/site-ip-access-1794317723'
readonly target=/var/www/erc
readonly vhost=/etc/nginx/sites-available/erc-hub-domain
readonly enabled_vhost=/etc/nginx/sites-enabled/erc-hub-domain
readonly policy_dir=/var/lib/erc-hub/ip-access
readonly policy="$policy_dir/policy.json"
readonly -a existing=(src/bootstrap.php public/index.php views/site-admin.php)
readonly -a new=(src/IpAccessPolicy.php src/ip-access-check.php public/assets/site-ip-access.js public/assets/site-ip-access.css)
readonly -a files=("${new[@]}" "${existing[@]}")
exec 9>/run/lock/erc-hub-publish.lock
flock -n 9
for name in ip-access.tar ip-access-base.sha256; do
    [[ -f "$upload/$name" && ! -L "$upload/$name" && $(stat -c %U "$upload/$name") == sam ]]
done
backup=$(mktemp -d /var/backups/erc-hub/patches/site-ip-access-20261110-XXXXXX)
release="$backup/release"
install -d -m 0700 "$release"
install -m 0600 "$upload/ip-access.tar" "$backup/ip-access.tar"
install -m 0600 "$upload/ip-access-base.sha256" "$backup/ip-access-base.sha256"
cd "$backup"
printf '%s  %s\n' 'fe4b4878ad39f4212f06d731c28c6415307d5842d19d1952375a32e26695d786' ip-access.tar '18441420d16431597b66aaf2887fcc94981792dd10eb67a503f74f7c60dea71c' ip-access-base.sha256 | sha256sum -c -
cd "$target"
sha256sum -c "$backup/ip-access-base.sha256"
for file in "${files[@]}"; do
    [[ ! -L "$target/$file" && $(realpath "$target/${file%/*}") == "$target/${file%/*}" ]]
done
for file in "${new[@]}"; do [[ ! -e "$target/$file" ]]; done
[[ -f "$vhost" && ! -L "$vhost" && $(realpath "$enabled_vhost") == "$vhost" ]]
[[ ! -L "$policy_dir" && ! -L "$policy" ]]
cp -a "$vhost" "$backup/nginx-original.conf"
origin() { curl --fail --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 "https://erchub.co.uk/$1"; }
origin health >/dev/null
nginx -t
php-fpm8.5 -t
tar -xf "$backup/ip-access.tar" --no-same-owner -C "$release"
for file in "${files[@]}"; do
    if [[ "$file" == *.php ]]; then /usr/bin/php -l "$release/$file" >/dev/null; fi
done
/usr/bin/php "$release/tests/test_ip_access.php"
python3 - "$release/deploy/nginx-erc-hub-domain.conf" "$backup/nginx-original.conf" "$backup/nginx-candidate.conf" <<'PY'
from pathlib import Path
import sys

source, original, candidate = [Path(path) for path in sys.argv[1:]]
template = source.read_text()
current = original.read_text()
start = "    # ERC Hub IP Access\n"
end = "    # End ERC Hub IP Access\n"
gate = template[template.index(start):template.index(end) + len(end)]
body_size = "    client_max_body_size 35m;\n"
php_config = "        fastcgi_param ERC_HUB_CONFIG /etc/erc-hub/config.php;\n"
if start in current or "auth_request /_erc_hub_ip_access" in current or current.count(body_size) != 1 or current.count(php_config) != 1:
    raise SystemExit("Live Nginx configuration did not match the expected ERC Hub TLS host.")
candidate.write_text(current.replace(body_size, body_size + "\n" + gate)
    .replace(php_config, php_config + "        fastcgi_param ERC_HUB_IP_ACCESS_PATH $erc_hub_ip_access_path;\n"))
PY

declare -a staged=() replaced=()
nginx_changed=0
rollback() {
    status=$?
    trap - ERR
    set +e
    restore_failed=0
    if [[ "$nginx_changed" == 1 ]]; then
        restore=$(mktemp /etc/nginx/sites-available/.erc-ip-restore-XXXXXX) &&
            cp -a "$backup/nginx-original.conf" "$restore" &&
            mv -T "$restore" "$vhost" &&
            nginx -t && systemctl reload nginx || restore_failed=1
    fi
    for file in "${replaced[@]}"; do
        if [[ -f "$backup/original/$file" ]]; then
            restore=$(mktemp "$target/${file%/*}/.erc-ip-restore-XXXXXX") &&
                cp -a "$backup/original/$file" "$restore" &&
                mv -T "$restore" "$target/$file" || restore_failed=1
        elif [[ -f "$target/$file" ]]; then
            mkdir -p "$backup/failed/${file%/*}" &&
                mv -T "$target/$file" "$backup/failed/$file" || restore_failed=1
        fi
    done
    for temporary in "${staged[@]}"; do rm -f -- "$temporary"; done
    if (("${#replaced[@]}" > 0)); then systemctl reload php8.5-fpm.service || restore_failed=1; fi
    printf 'IP Access deployment stopped. Backup: %s. Restore error: %s\n' "$backup" "$restore_failed" >&2
    exit "$status"
}
trap rollback ERR
for index in "${!files[@]}"; do
    file=${files[$index]}
    staged[$index]=$(mktemp "$target/${file%/*}/.erc-ip-access-XXXXXX")
    if [[ -f "$target/$file" ]]; then
        install -d -m 0700 "$backup/original/${file%/*}"
        cp -a "$target/$file" "$backup/original/$file"
        cp -a "$target/$file" "${staged[$index]}"
        cat "$release/$file" > "${staged[$index]}"
    elif [[ "$file" == public/assets/* ]]; then
        install -o root -g www-data -m 0644 "$release/$file" "${staged[$index]}"
    else
        install -o root -g www-data -m 0640 "$release/$file" "${staged[$index]}"
    fi
done
install -d -o www-data -g www-data -m 0700 "$policy_dir"
if [[ ! -e "$policy" ]]; then
    /usr/bin/php -r 'require $argv[1]; echo json_encode(ERCHub\IpAccessPolicy::DEFAULT_POLICY, JSON_THROW_ON_ERROR), PHP_EOL;' \
        "$release/src/IpAccessPolicy.php" > "$backup/ip-policy-default.json"
    seed=$(mktemp "$policy_dir/.policy-XXXXXX")
    install -o www-data -g www-data -m 0600 "$backup/ip-policy-default.json" "$seed"
    mv -T "$seed" "$policy"
fi
for index in "${!files[@]}"; do
    replaced+=("${files[$index]}")
    mv -T "${staged[$index]}" "$target/${files[$index]}"
done
systemctl reload php8.5-fpm.service
runuser -u www-data -- /usr/bin/php -r 'require $argv[1]; if ((new ERCHub\IpAccessPolicy($argv[2]))->state() !== ERCHub\IpAccessPolicy::DEFAULT_POLICY) throw new RuntimeException("The initial live policy must allow all addresses.");' "$target/src/IpAccessPolicy.php" "$policy"
/bin/bash "$release/runtime/site-ip-access-20261110/smoke-ip-access.sh" "$release/deploy/nginx-erc-hub-domain.conf" "$backup"

cmp -s "$vhost" "$backup/nginx-original.conf"
candidate=$(mktemp /etc/nginx/sites-available/.erc-ip-access-XXXXXX)
install -o root -g root -m 0644 "$backup/nginx-candidate.conf" "$candidate"
nginx_changed=1
mv -T "$candidate" "$vhost"
nginx -t
systemctl reload nginx
origin health
origin login >/dev/null
status=$(curl --silent --show-error --max-time 15 --resolve erchub.co.uk:443:127.0.0.1 -o /dev/null -w '%{http_code}' \
    https://erchub.co.uk/_erc_hub_ip_access)
[[ "$status" == 404 ]]
for file in "${files[@]}"; do
    cmp -s "$target/$file" "$release/$file"
    if [[ "$file" == public/assets/* ]]; then
        served=$(origin "${file#public/}" | sha256sum | cut -d ' ' -f 1)
        [[ "$served" == $(sha256sum "$release/$file" | cut -d ' ' -f 1) ]]
    fi
done
trap - ERR
printf '\nIP Access published in Allow All mode. Backup: %s\n' "$backup"
