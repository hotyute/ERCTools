#!/bin/bash
set -Eeuo pipefail
umask 077
source_config=$1
backup=$2
test_root=$(mktemp -d /var/tmp/erc-hub-ip-smoke-XXXXXX)
test_pid=
cleanup() {
    status=$?
    trap - EXIT
    if [[ -n "$test_pid" ]]; then
        kill -QUIT "$test_pid" 2>/dev/null || true
        wait "$test_pid" 2>/dev/null || true
    fi
    if [[ "$status" != 0 && -f "$test_root/error.log" ]]; then
        tail -n 15 "$test_root/error.log" >&2
    fi
    mv -T "$test_root" "$backup/network-smoke"
    exit "$status"
}
trap cleanup EXIT
chown root:www-data "$test_root"
chmod 0750 "$test_root"
port=$(python3 - <<'PY'
import socket
with socket.socket() as connection:
    connection.bind(("127.0.0.1", 0))
    print(connection.getsockname()[1])
PY
)
python3 - "$source_config" "$test_root" "$port" <<'PY'
from pathlib import Path
import sys

source = Path(sys.argv[1]).read_text()
directory = Path(sys.argv[2])
port = sys.argv[3]
vhost = (source.replace("listen 80;", f"listen 127.0.0.1:{port};")
    .replace("    listen [::]:80;\n", "")
    .replace("server_name erchub.co.uk www.erchub.co.uk;", "server_name localhost;")
    .replace("/var/lib/erc-hub/ip-access/policy.json", str(directory / "policy.json"))
    .replace("access_log /var/log/nginx/erc-hub-domain.access.log;", "access_log off;")
    .replace("error_log /var/log/nginx/erc-hub-domain.error.log;", f"error_log {directory}/error.log;")
    .replace("include snippets/fastcgi-php.conf;",
             "include /etc/nginx/fastcgi_params;\n        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;"))
if f"listen 127.0.0.1:{port};" not in vhost or "listen [::]" in vhost:
    raise SystemExit("The IP policy test must listen only on loopback.")
(directory / "nginx.conf").write_text(
    f"user www-data;\npid {directory}/nginx.pid;\nerror_log {directory}/error.log;\n"
    "events { worker_connections 64; }\nhttp {\n"
    f"client_body_temp_path {directory}/client-body;\nfastcgi_temp_path {directory}/fastcgi;\n"
    + vhost + "\n}\n"
)
PY
write_policy() {
    local temporary
    temporary=$(mktemp "$test_root/.policy-XXXXXX")
    printf '%s\n' "$1" > "$temporary"
    chown www-data:www-data "$temporary"
    chmod 0600 "$temporary"
    mv -T "$temporary" "$test_root/policy.json"
}
write_policy '{"revision":0,"default":"allow","whitelist":[],"blacklist":["127.0.0.2"]}'
nginx -t -c "$test_root/nginx.conf"
nginx -c "$test_root/nginx.conf" -g 'daemon off;' > "$test_root/nginx.log" 2>&1 &
test_pid=$!

http_status() {
    local address=$1 path=$2
    shift 2
    curl --silent --show-error --max-time 12 --noproxy '*' --interface "$address" -o /dev/null \
        -w '%{http_code}' "http://127.0.0.1:$port$path" "$@"
}
expect() {
    local expected=$1 address=$2 path=$3 got
    shift 3
    got=$(http_status "$address" "$path" "$@")
    if [[ "$got" != "$expected" ]]; then
        printf '%s from %s returned %s (expected %s).\n' "$path" "$address" "$got" "$expected" >&2
        return 1
    fi
}
for attempt in {1..25}; do
    if [[ "$(http_status 127.0.0.1 /health 2>/dev/null)" == 200 ]]; then break; fi
    sleep .15
done
expect 200 127.0.0.1 /login
expect 200 127.0.0.1 /assets/site-ip-access.css
expect 404 127.0.0.1 /_erc_hub_ip_access
expect 403 127.0.0.2 /login
expect 403 127.0.0.2 /assets/app.css -H 'X-Forwarded-For: 127.0.0.1' -H 'X-Real-IP: 127.0.0.1'

write_policy '{"revision":1,"default":"deny","whitelist":["127.0.0.2"],"blacklist":["127.0.0.1"]}'
expect 403 127.0.0.1 /login
expect 200 127.0.0.1 /health
expect 200 127.0.0.2 /login
expect 200 127.0.0.2 /assets/site-ip-access.js
expect 401 127.0.0.2 /api/admin/site-admin/ip-access
expect 403 127.0.0.1 /api/admin/site-admin/ip-access -H 'X-Forwarded-For: 127.0.0.2' -H 'Content-Type: application/json' --data '{}'
write_policy '{"revision":2}'
expect 500 127.0.0.2 /assets/app.css

echo 'Nginx IP Access passed: sign-in, assets, API, forged headers, live policy reloads, server probes and invalid-policy handling.'
