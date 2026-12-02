#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

readonly incoming=/var/lib/erc-tools/ntis/incoming/event
readonly archives=/var/lib/erc-tools/ntis/archives
readonly mount_options=loop,ro,nosuid,nodev,noexec
readonly today=$(date -u +%F)

[[ $EUID == 0 && -d "$incoming" && $(realpath "$incoming") == "$incoming" ]]
exec 9>/run/lock/erc-ntis-archive.lock
flock -x 9
if [[ ! -d "$archives" ]]; then install -d -m 0750 -o root -g erc-ntis "$archives"; fi
[[ $(realpath "$archives") == "$archives" && $(stat -c %U:%G:%a "$archives") == root:erc-ntis:750 ]]

mounted_below() {
    findmnt --raw --noheadings --output TARGET |
        awk -v directory="$1" '$0 == directory || index($0, directory "/") == 1 { found=1 } END { exit !found }'
}

archive_period() (
    local period=$1 date_path source last_day image saved spare work temporary pending_fstab switched=false committed=false
    case "$period" in
        ????-??) last_day=$(date -u -d "$period-01 + 1 month - 1 day" +%F) ;;
        ????-??-??) last_day=$(date -u -d "$period" +%F); [[ $last_day == "$period" ]] ;;
        *) return 1 ;;
    esac
    [[ $last_day < $(date -u -d "$today - 1 day" +%F) ]]
    date_path=$(tr -s '-' '/' <<< "$period")
    source="$incoming/$date_path"
    image="$archives/event-$period.squashfs"
    saved="$source.archive-original"
    spare="$source.archive-mount"
    [[ -d "$source" && $(realpath "$source") == "$source" && ! -e "$saved" && ! -L "$saved" ]]
    [[ ! -e "$spare" && ! -L "$spare" && ! -e "$image" && ! -L "$image" ]]
    ! mounted_below "$source"
    if findmnt --fstab --noheadings --mountpoint "$source" >/dev/null; then return 1; fi

    work=$(mktemp -d /run/erc-ntis-archive.XXXXXX)
    temporary=
    pending_fstab=
    cleanup() {
        local status=$? restored=false
        trap - EXIT INT TERM
        set +e
        if mountpoint -q "$work/check"; then umount "$work/check"; fi
        if [[ $committed == false ]]; then
            if [[ $switched == true ]] && mountpoint -q "$source"; then umount "$source"; fi
            if [[ -d "$saved" ]]; then
                if [[ -d "$source" ]]; then rmdir -- "$source"; fi
                mv -T -- "$saved" "$source" && restored=true
            elif [[ -d "$source" ]]; then
                restored=true
            fi
            if [[ $restored == true ]]; then rm -f -- "$image"; fi
        fi
        if [[ -n "$temporary" ]]; then rm -f -- "$temporary"; fi
        if [[ -n "$pending_fstab" ]]; then rm -f -- "$pending_fstab"; fi
        if [[ -d "$spare" ]]; then rmdir -- "$spare"; fi
        if [[ -d "$work/check" ]]; then rmdir -- "$work/check"; fi
        rm -f -- "$work/differences" "$work/fstab"
        rmdir -- "$work"
        exit "$status"
    }
    trap cleanup EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM

    # Reserve the mountpoint and configuration file before packing so the first
    # archive can also be made when the filesystem has very few free inodes.
    mkdir -m 0755 -- "$spare" "$work/check"
    pending_fstab=$(mktemp /etc/.erc-ntis-fstab.XXXXXX)
    temporary=$(mktemp "$archives/.event-$period.XXXXXX")
    printf 'Packing the NTIS event archive for %s\n' "$period"
    nice -n 10 mksquashfs "$source" "$temporary" -noappend -no-progress -quiet \
        -processors 4 -comp zstd -Xcompression-level 1
    chown root:erc-ntis "$temporary"
    chmod 0640 "$temporary"
    sync "$temporary"
    mount -t squashfs -o "$mount_options" "$temporary" "$work/check"
    nice -n 10 rsync -aHcni --numeric-ids --delete -- "$source/" "$work/check/" > "$work/differences"
    if [[ -s "$work/differences" ]]; then
        printf 'The archive differs from its source: %s paths\n' "$(wc -l < "$work/differences")" >&2
        return 1
    fi
    umount "$work/check"

    mv -T -- "$temporary" "$image"
    cp -p -- /etc/fstab "$work/fstab"
    cp -p -- /etc/fstab "$pending_fstab"
    printf '\n%s %s squashfs %s,nofail,x-systemd.automount 0 0\n' "$image" "$source" "$mount_options" >> "$pending_fstab"
    [[ $(findmnt --fstab --tab-file "$pending_fstab" --noheadings --output SOURCE --mountpoint "$source") == "$image" ]]
    mv -T -- "$source" "$saved"
    switched=true
    mv -T -- "$spare" "$source"
    mount -t squashfs -o "$mount_options" "$image" "$source"
    [[ $(findmnt --noheadings --output FSTYPE --mountpoint "$source") == squashfs ]]
    cmp -s -- /etc/fstab "$work/fstab"
    mv -T -- "$pending_fstab" /etc/fstab
    committed=true
    sync "$archives" /etc/fstab

    # The mounted image has been compared byte for byte and keeps all of the
    # original payload and metadata paths used by the NTIS replay database.
    [[ $(realpath "$saved") == "$saved" ]]
    ! mounted_below "$saved"
    nice -n 10 find "$saved" -xdev -depth -delete
    systemctl daemon-reload
    printf 'Compacted and mounted the NTIS event archive for %s.\n' "$period"
    df -i -- "$incoming"
)

if [[ $# == 1 && $1 =~ ^[0-9]{4}-[0-9]{2}(-[0-9]{2})?$ ]]; then
    archive_period "$1"
elif [[ $# == 0 ]]; then
    # Look at closed months only. This avoids competing with the receiver's
    # writes and reduces the number of archive mounts on the host.
    for directory in "$incoming"/[0-9][0-9][0-9][0-9]/[0-9][0-9]; do
        [[ -d "$directory" && ! -L "$directory" ]] || continue
        year_month=$(basename "$(dirname "$directory")")-$(basename "$directory")
        if [[ $(date -u -d "$year_month-01 + 1 month - 1 day" +%F) < $(date -u -d "$today - 1 day" +%F) ]] &&
            ! mounted_below "$directory" && ! findmnt --fstab --noheadings --mountpoint "$directory" >/dev/null; then
            archive_period "$year_month"
            break
        fi
    done
else
    printf 'Usage: %s [YYYY-MM or YYYY-MM-DD]\n' "$0" >&2
    exit 64
fi
