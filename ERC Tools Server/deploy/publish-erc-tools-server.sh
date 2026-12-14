#!/bin/bash
set -euo pipefail
umask 077

mode=${1:-}
release_id=${2:-}
expected_hash=${3:-}
server_dir='/home/sam/Desktop/ERC Files/server'
server_exe='ERC Tools Server.exe'
wine='/usr/bin/wine'
listen_port=8081

fail() { printf '%s\n' "$*" >&2; exit 1; }
checksum() { sha256sum -- "$1" | cut -d ' ' -f 1; }

[[ "$mode" == preflight || "$mode" == deploy ]] || fail 'Invalid publish mode.'
[[ "$release_id" =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{8}$ ]] || fail 'Invalid release ID.'
[[ "$mode" != deploy || "$expected_hash" =~ ^[0-9a-f]{64}$ ]] || fail 'Invalid release SHA-256.'
[[ $(id -un) == sam ]] || fail 'Unexpected Ubuntu account.'
cd -- "$server_dir"
[[ $(pwd -P) == "$server_dir" ]] || fail 'Unexpected physical server directory.'

healthy() {
    local response
    response=$(curl -fsS --max-time 2 "http://127.0.0.1:$listen_port/health") || return 1
    [[ "$response" == *'"ok":true'* && "$response" == *'"service":"erc-tools-server"'* ]]
}

is_server_process() {
    local pid=$1 arg
    local -a argv=()
    [[ "$pid" =~ ^[0-9]+$ ]] || return 1
    [[ $(stat -c %u "/proc/$pid" 2>/dev/null) == "$(id -u)" &&
        $(readlink -f "/proc/$pid/cwd" 2>/dev/null) == "$server_dir" ]] || return 1
    mapfile -d '' -t argv < "/proc/$pid/cmdline" || return 1
    [[ ${argv[0]:-} == "$server_exe" ]] || return 1
    # Wine pads argv with empty slots. Reject any actual argument rather than
    # silently changing a server that was started with a different config.
    for arg in "${argv[@]:1}"; do
        [[ -z "$arg" ]] || return 1
    done
}

preflight() {
    local pid
    local -a matches=()
    [[ -f "$server_exe" && ! -L "$server_exe" && -r server_config.json && -w . && -x "$wine" ]] ||
        fail 'Server executable, configuration, Wine, or write access is missing.'
    for program in curl flock sha256sum base64 pgrep ss nohup; do
        command -v "$program" >/dev/null || fail "Required program not found: $program"
    done
    while IFS= read -r pid; do
        if is_server_process "$pid"; then matches+=("$pid"); fi
    done < <(pgrep -u "$(id -u)" -x 'ERC Tools Serve' || true)
    [[ ${#matches[@]} == 1 ]] ||
        fail 'Expected one running ERC Tools Wine process with the default config in the live directory. Start it from GNOME first if it is stopped.'
    old_pid=${matches[0]}
    healthy || fail 'The current ERC Tools server is not healthy; stopping before any replacement.'
}

if [[ "$mode" == preflight ]]; then
    preflight
    printf 'ERC Tools preflight: OK (PID %s)\n' "$old_pid"
    exit 0
fi

[[ ! -L .erc-tools-update.lock ]] || fail 'Unexpected publish lock path.'
exec 9>.erc-tools-update.lock
flock -n 9 || fail 'Another ERC Tools deployment is in progress.'
preflight

backup="$server_exe.before-$release_id.bak"
launch_log="erc-tools-server-$release_id.log"
publish_log="erc-tools-publish-$release_id.log"
for path in "$backup" "$launch_log" "$publish_log"; do
    [[ ! -e "$path" && ! -L "$path" ]] || fail "Release path already exists: $path"
done

wine_env=()
while IFS= read -r -d '' entry; do
    case "$entry" in
        DISPLAY=*|XAUTHORITY=*|WAYLAND_DISPLAY=*|XDG_RUNTIME_DIR=*|DBUS_SESSION_BUS_ADDRESS=*|WINEPREFIX=*|WINEARCH=*|WINEDEBUG=*|WINEDLLOVERRIDES=*|LANG=*|LC_*=*)
            wine_env+=("$entry")
            ;;
    esac
done < "/proc/$old_pid/environ"

stage=''
restore=''
cleanup() {
    if [[ -n "$stage" ]]; then rm -f -- "$stage"; fi
    if [[ -n "$restore" ]]; then rm -f -- "$restore"; fi
}
trap cleanup EXIT
stage=$(mktemp -- "$server_dir/.erc-tools-stage.$release_id.XXXXXX")
# Windows sends a CRLF-terminated Base64 stream. The checksum below validates
# the exact decoded executable before the live process is touched.
base64 -di > "$stage"
[[ $(checksum "$stage") == "$expected_hash" ]] ||
    fail 'The uploaded executable checksum does not match. Live server unchanged.'

wait_closed() {
    local deadline=$((SECONDS + 12)) listeners
    while ((SECONDS < deadline)); do
        listeners=$(ss -H -ltn "sport = :$listen_port") || return 1
        if [[ -z "$listeners" ]]; then return 0; fi
        sleep 1
    done
    return 1
}

start_server() {
    ( exec 9>&-; exec nohup env "${wine_env[@]}" "$wine" "$server_exe" ) </dev/null >> "$launch_log" 2>&1 &
    new_pid=$!
}

wait_started() {
    local deadline=$((SECONDS + 20))
    while ((SECONDS < deadline)); do
        if is_server_process "$new_pid" && healthy 2>/dev/null; then return 0; fi
        if ! kill -0 -- "$new_pid" 2>/dev/null; then return 1; fi
        sleep 1
    done
    return 1
}

roll_out() {
    local previous_hash
    is_server_process "$old_pid" && healthy || fail 'The live process changed while uploading. Live executable unchanged.'
    previous_hash=$(checksum "$server_exe")
    cp -p -- "$server_exe" "$backup"
    [[ $(checksum "$backup") == "$previous_hash" ]] || fail 'Backup checksum failed. Live server unchanged.'
    chmod --reference="$server_exe" "$stage"
    printf 'Backup: %s/%s\n' "$server_dir" "$backup"

    kill -TERM -- "$old_pid"
    wait_closed || fail "Port $listen_port remains busy. The original executable was not replaced."
    if ! mv -T -- "$stage" "$server_exe"; then
        start_server
        wait_started || fail 'Installation failed, and the old server did not restart.'
        fail 'Installation failed; the old server was restarted and is healthy.'
    fi
    stage=''

    start_server
    if wait_started && [[ $(checksum "$server_exe") == "$expected_hash" ]]; then
        printf 'ERC Tools restarted under Wine (PID %s).\n' "$new_pid"
        printf 'Release SHA-256: %s\n' "$expected_hash"
        printf 'Server log: %s/%s\n' "$server_dir" "$launch_log"
        return 0
    fi

    printf 'New release failed verification; rolling back.\n' >&2
    if [[ $(stat -c %u "/proc/$new_pid" 2>/dev/null || true) == "$(id -u)" &&
        $(readlink -f "/proc/$new_pid/cwd" 2>/dev/null || true) == "$server_dir" ]]; then
        kill -TERM -- "$new_pid" 2>/dev/null || true
    fi
    restore=$(mktemp -- "$server_dir/.erc-tools-restore.$release_id.XXXXXX")
    cp -p -- "$backup" "$restore"
    [[ $(checksum "$restore") == "$previous_hash" ]] || fail 'Rollback file checksum failed.'
    mv -T -- "$restore" "$server_exe"
    restore=''
    wait_closed || fail "Original executable restored; port $listen_port is still busy."
    start_server
    wait_started || fail 'Original executable restored, but the old server did not come back healthy.'
    fail 'The previous release was restored and is healthy.'
}

# The replacement/rollback continues if PuTTY disconnects after the upload.
# Keep the lock in this worker, but never pass it to the running Wine server.
( set -C; : > "$launch_log"; : > "$publish_log" ) ||
    fail 'Could not create the release logs. Live server unchanged.'
(
    trap '' HUP
    trap cleanup EXIT
    exec </dev/null >> "$publish_log" 2>&1
    roll_out
) &
worker=$!
trap - EXIT
status=0
wait "$worker" || status=$?
cat -- "$publish_log"
printf 'Publish log: %s/%s\n' "$server_dir" "$publish_log"
exit "$status"
