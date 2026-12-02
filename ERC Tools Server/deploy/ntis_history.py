#!/usr/bin/env python3
"""Discard completed NTIS payloads and expire old feed receipts and errors."""

import argparse
import calendar
import json
import os
import re
import shutil
import stat
import subprocess
import tempfile
import time
from dataclasses import dataclass
from datetime import date, timedelta, timezone
from pathlib import Path

import ntis_receiver


BATCH_ROWS = 5000
FEEDS = ("event", "network-model")
EXPIRABLE = "received_at < ? AND (processed_at IS NOT NULL OR feed = 'network-model')"
COMPLETED = "feed = 'network-model' OR (processed_at IS NOT NULL AND processed_at NOT LIKE 'ERROR: %')"
COMPLETED_PAYLOADS = (
    "FROM message_payloads JOIN messages ON message_id = id "
    f"WHERE ({COMPLETED})"
)
IMAGE_NAME = re.compile(r"event-(\d{4}-\d{2}(?:-\d{2})?)\.squashfs")


def history_cutoff(now, days):
    today = now.astimezone(timezone.utc).replace(hour=0, minute=0, second=0, microsecond=0)
    return today - timedelta(days=min(days, today.toordinal() - 1))


def require_ready_projection(db):
    if (
        ntis_receiver.metadata_get(db, "traffic_england_schema_version") != ntis_receiver.TRAFFIC_ENGLAND_SCHEMA_VERSION
        or ntis_receiver.metadata_get(db, "traffic_england_rebuild_pending", "0") == "1"
    ):
        raise RuntimeError("Raw history expiry requires a settled traffic projection.")


def expire_publications(db, cutoff):
    """Free SQLite pages in short transactions without holding the intake writer."""
    require_ready_projection(db)
    before = cutoff.isoformat()
    high_water = db.execute("SELECT MAX(id) FROM messages").fetchone()[0] or 0
    cursor = 0
    removed = 0
    while cursor < high_water:
        end = db.execute(
            "SELECT id FROM messages WHERE id > ? AND id <= ? ORDER BY id LIMIT 1 OFFSET ?",
            (cursor, high_water, BATCH_ROWS - 1),
        ).fetchone()
        end = end[0] if end else high_water
        params = (cursor, end, before)
        query = f"FROM messages WHERE id > ? AND id <= ? AND {EXPIRABLE}"
        if db.execute("SELECT 1 " + query + " LIMIT 1", params).fetchone():
            with db:
                db.execute("BEGIN IMMEDIATE")
                require_ready_projection(db)
                deleted = db.execute("DELETE " + query, params).rowcount
                if deleted and not removed:
                    previous = ntis_receiver.metadata_get(db, ntis_receiver.HISTORY_PRUNED_KEY)
                    ntis_receiver.metadata_set(db, ntis_receiver.HISTORY_PRUNED_KEY, max(previous, before))
                removed += deleted
            # Give the live intake and incident processor a turn between writes.
            time.sleep(0.025)
        cursor = end
    return removed


def discard_processed_payloads(db):
    """Remove originals that predate processing-time cleanup, keeping their receipts."""
    removed = 0
    while True:
        with db:
            db.execute("BEGIN IMMEDIATE")
            require_ready_projection(db)
            deleted = db.execute(
                "DELETE FROM message_payloads WHERE message_id IN ("
                f"SELECT message_id {COMPLETED_PAYLOADS} LIMIT ?)", (BATCH_ROWS,),
            ).rowcount
            if deleted and not removed:
                ntis_receiver.mark_history_incomplete(db)
        if not deleted:
            return removed
        removed += deleted
        time.sleep(0.025)


def protected_file_days(db, root, cutoff=None):
    """Return legacy dates still needed for processing or recent failures."""
    prefix = (root / "incoming").as_posix() + "/"
    days = set()
    for field in ("path", "metadata_path"):
        query = (
            f"SELECT DISTINCT substr({field}, ?, 24) FROM messages "
            f"WHERE instr({field}, ?) = 1 AND NOT ({COMPLETED})"
        )
        params = [len(prefix) + 1, prefix]
        if cutoff is not None:
            query += f" AND NOT ({EXPIRABLE})"
            params.append(cutoff.isoformat())
        for (relative,) in db.execute(query, params):
            feed, separator, suffix = relative.partition("/")
            if separator and feed in FEEDS:
                try:
                    days.add((feed, date.fromisoformat(suffix[:10].replace("/", "-"))))
                except ValueError:
                    continue
    return days


@dataclass(frozen=True)
class ArchiveBucket:
    directory: Path
    feed: str
    first: date
    last: date
    image: Path | None = None

    def unreferenced(self, protected):
        return not any(
            feed == self.feed and self.first <= day <= self.last for feed, day in protected
        )


def calendar_directories(parent, width):
    if parent.is_dir() and not parent.is_symlink():
        for path in parent.iterdir():
            if path.name.isascii() and path.name.isdecimal() and len(path.name) == width:
                if not path.is_symlink() and path.is_dir():
                    yield path


def legacy_buckets(root):
    incoming = root / "incoming"
    images = set()
    for image in (root / "archives").glob("event-*.squashfs"):
        match = IMAGE_NAME.fullmatch(image.name)
        if not match or image.is_symlink() or not image.is_file():
            continue
        period = match[1]
        try:
            first = date.fromisoformat(period if len(period) == 10 else period + "-01")
        except ValueError:
            continue
        last = first if len(period) == 10 else first.replace(day=calendar.monthrange(first.year, first.month)[1])
        directory = incoming / "event" / Path(*period.split("-"))
        images.add(directory)
        yield ArchiveBucket(directory, "event", first, last, image)
    for feed in FEEDS:
        for year in calendar_directories(incoming / feed, 4):
            for month in calendar_directories(year, 2):
                if month in images:
                    continue
                for directory in calendar_directories(month, 2):
                    if directory in images:
                        continue
                    try:
                        day = date(int(year.name), int(month.name), int(directory.name))
                    except ValueError:
                        continue
                    yield ArchiveBucket(directory, feed, day, day)


def mounts():
    output = subprocess.check_output(
        ["findmnt", "--json", "--list", "--output", "TARGET,SOURCE,FSTYPE"], text=True
    )
    return json.loads(output)["filesystems"]


def conflicting_mounts(directory, incoming):
    return [
        row for row in mounts()
        if (target := Path(row["target"])).is_relative_to(directory)
        or (target.is_relative_to(incoming) and directory.is_relative_to(target))
    ]


def without_archive_mount(text, bucket):
    kept = []
    matching = 0
    for line in text.splitlines(keepends=True):
        parts = line.partition("#")[0].split()
        if not parts or (parts[0] != str(bucket.image) and (len(parts) < 2 or parts[1] != str(bucket.directory))):
            kept.append(line)
            continue
        if parts[:3] != [str(bucket.image), str(bucket.directory), "squashfs"]:
            raise RuntimeError(f"Unexpected fstab entry for {bucket.directory}")
        matching += 1
    if matching > 1:
        raise RuntimeError(f"Multiple fstab entries for {bucket.directory}")
    return "".join(kept)


def update_fstab(path, previous, updated):
    original = path.stat()
    with tempfile.NamedTemporaryFile(
        dir=path.parent, prefix=".erc-ntis-retention-", mode="w", encoding="utf-8", newline="", delete=False
    ) as output:
        staged = Path(output.name)
        try:
            output.write(updated)
            output.flush()
            os.fchown(output.fileno(), original.st_uid, original.st_gid)
            os.fchmod(output.fileno(), stat.S_IMODE(original.st_mode))
            os.fsync(output.fileno())
            if path.read_bytes().decode() != previous:
                raise RuntimeError("fstab changed during archive expiry.")
            os.replace(staged, path)
        finally:
            staged.unlink(missing_ok=True)


def expire_image(bucket, incoming, fstab=Path("/etc/fstab")):
    image, directory = bucket.image, bucket.directory
    if not image or image.resolve(strict=True) != image or image.stat().st_uid != 0 or fstab.is_symlink():
        raise RuntimeError(f"Unexpected archive or fstab for {directory}")
    previous = fstab.read_bytes().decode()
    updated = without_archive_mount(previous, bucket)
    for row in conflicting_mounts(directory, incoming):
        if Path(row["target"]) != directory:
            raise RuntimeError(f"Nested or parent mount for archive {directory}")
        if row["fstype"] == "squashfs" and row["source"].startswith("/dev/loop"):
            backing = subprocess.check_output(
                ["losetup", "--noheadings", "--output", "BACK-FILE", row["source"]], text=True
            ).strip()
            if Path(backing) == image:
                continue
        if row["fstype"] != "autofs" or row["source"] != "systemd-1" or updated == previous:
            raise RuntimeError(f"Unexpected mount for archive {directory}")
    unit = subprocess.check_output(
        ["systemd-escape", "--path", "--suffix=automount", str(directory)], text=True
    ).strip()
    if subprocess.run(["systemctl", "is-active", "--quiet", unit], check=False).returncode == 0:
        subprocess.run(["systemctl", "stop", unit], check=True)
    if previous != updated:
        update_fstab(fstab, previous, updated)
        subprocess.run(["systemctl", "daemon-reload"], check=True)
    if conflicting_mounts(directory, incoming):
        subprocess.run(["umount", "--", str(directory)], check=True)
    # Loop detachment can finish shortly after umount returns.
    deadline = time.monotonic() + 3.0
    while subprocess.check_output(["losetup", "-j", str(image)], text=True).strip():
        if time.monotonic() >= deadline:
            raise RuntimeError(f"Archive loop device is still attached: {image}")
        time.sleep(0.1)
    if conflicting_mounts(directory, incoming):
        raise RuntimeError(f"Archive is still mounted: {directory}")
    image.unlink()
    if directory.is_dir() and next(directory.iterdir(), None) is None:
        directory.rmdir()


def expire_legacy(root, buckets):
    incoming = root / "incoming"
    for bucket in sorted(buckets, key=lambda entry: entry.first):
        directory = bucket.directory
        if directory.resolve() != directory or not directory.is_relative_to(incoming):
            raise RuntimeError(f"Unexpected NTIS archive path: {directory}")
        if bucket.image:
            expire_image(bucket, incoming)
        else:
            if conflicting_mounts(directory, incoming):
                raise RuntimeError(f"Refusing to delete files at a mounted path: {directory}")
            shutil.rmtree(directory)
        print(f"Expired {bucket.feed} raw files for {bucket.first} through {bucket.last}.", flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--days", type=int, help="Override the saved retention window for this run.")
    parser.add_argument("--apply", action="store_true", help="Expire history; preview when omitted.")
    args = parser.parse_args()
    if args.days is not None and not ntis_receiver.valid_history_days(args.days):
        parser.error("--days must be a positive whole number within the supported range")
    if args.apply and getattr(os, "geteuid", lambda: -1)() != 0:
        parser.error("--apply requires root to maintain legacy archive mounts")

    root = ntis_receiver.DATA_DIR
    if root.resolve(strict=True) != root or not (root / "messages.sqlite3").is_file():
        raise RuntimeError("Expected the configured NTIS archive and database.")
    if args.apply and args.days is None:
        # Any request that arrives after this claim can start another pass.
        (root / ntis_receiver.HISTORY_REQUEST_FILE).unlink(missing_ok=True)
    with ntis_receiver.open_database() as db:
        days = args.days if args.days is not None else ntis_receiver.history_retention_days(db)
        cutoff = history_cutoff(ntis_receiver.utc_now(), days)
        require_ready_projection(db)
        if args.apply:
            count = expire_publications(db, cutoff)
            discarded = discard_processed_payloads(db)
            protected = protected_file_days(db, root)
            print(f"Expired {count:,} feed records received before {cutoff.date()} UTC.", flush=True)
            print(f"Discarded {discarded:,} completed payloads and kept their receipts.", flush=True)
        else:
            count = db.execute(f"SELECT COUNT(*) FROM messages WHERE {EXPIRABLE}", (cutoff.isoformat(),)).fetchone()[0]
            discarded = db.execute(
                f"SELECT COUNT(*) {COMPLETED_PAYLOADS} AND NOT ({EXPIRABLE})", (cutoff.isoformat(),)
            ).fetchone()[0]
            protected = protected_file_days(db, root, cutoff)
            print(f"Preview: {count:,} feed records are eligible before {cutoff.date()} UTC.")
            print(f"Preview: {discarded:,} additional completed payloads can be discarded.")
    buckets = [bucket for bucket in legacy_buckets(root) if bucket.unreferenced(protected)]
    packed = sum(bucket.image is not None for bucket in buckets)
    print(f"Eligible legacy storage: {len(buckets) - packed} daily folders and {packed} archive images.", flush=True)
    if args.apply and buckets:
        with ntis_receiver.open_database() as db:
            db.execute("BEGIN IMMEDIATE")
            require_ready_projection(db)
            ntis_receiver.mark_history_incomplete(db)
        expire_legacy(root, buckets)


if __name__ == "__main__":
    main()
