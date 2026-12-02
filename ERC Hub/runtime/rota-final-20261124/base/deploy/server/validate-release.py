#!/usr/bin/env python3
import pathlib
import sys
import tarfile


def fail(message: str) -> None:
    raise SystemExit(f"Release validation failed: {message}")


if len(sys.argv) != 2:
    fail("archive path is required")

archive_path = pathlib.Path(sys.argv[1])
required = {
    "public/index.php",
    "public/assets/app.js",
    "public/assets/rota.js",
    "public/assets/admin-rota-lab.js",
    "public/assets/admin.js",
    "public/assets/account-creator.js",
    "public/assets/brew-fund.js",
    "public/assets/notice-board.js",
    "public/assets/notice-board-taxonomy.js",
    "public/assets/it-faults.js",
    "public/assets/countries.js",
    "public/assets/countries.css",
    "public/assets/messages.js",
    "public/assets/site-settings.js",
    "public/assets/site-editor.js",
    "public/assets/test-attempt.js",
    "public/assets/templates.js",
    "public/assets/threat-levels.js",
    "src/bootstrap.php",
    "src/AccountCreatorRepository.php",
    "src/BrewFundRepository.php",
    "src/LeaveRepository.php",
    "src/NotificationRepository.php",
    "src/AttachmentFile.php",
    "src/NoticeAttachmentRepository.php",
    "src/NoticeBoardRepository.php",
    "src/ITFaultRepository.php",
    "src/MessageRepository.php",
    "src/CountryRepository.php",
    "src/Mi5ThreatLevelSource.php",
    "src/PermissionRepository.php",
    "src/PortalSettingsRepository.php",
    "src/RotaRepository.php",
    "src/SiteEditorRepository.php",
    "src/TestCentreRepository.php",
    "src/TemplateRepository.php",
    "src/ThreatLevelRepository.php",
    "src/UserRepository.php",
    "views/notice-board.php",
    "views/it-faults.php",
    "views/countries.php",
    "views/messages.php",
    "views/site-settings.php",
    "views/account-creator.php",
    "views/brew-fund.php",
    "views/resources.php",
    "views/tools.php",
    "views/templates.php",
    "views/threat-levels.php",
    "views/navigation-modules.php",
    "deploy/server/verify-live.php",
    "deploy/server/configure-message-image-uploads",
    "database/schema.sql",
    "database/imports/country-profiles-2026.json",
}
seen: set[str] = set()
total_size = 0

with tarfile.open(archive_path, "r:gz") as archive:
    members = archive.getmembers()
    if len(members) > 2000:
        fail("too many archive members")
    for member in members:
        raw_name = member.name.replace("\\", "/")
        path = pathlib.PurePosixPath(raw_name)
        clean_name = str(path).removeprefix("./")
        if path.is_absolute() or ".." in path.parts:
            fail(f"unsafe path: {raw_name}")
        if not (member.isfile() or member.isdir()):
            fail(f"links and special files are not allowed: {raw_name}")
        if member.isfile():
            if member.size > 25 * 1024 * 1024:
                fail(f"file is too large: {raw_name}")
            total_size += member.size
            if clean_name in seen:
                fail(f"duplicate file: {raw_name}")
            seen.add(clean_name)

if total_size > 100 * 1024 * 1024:
    fail("release is larger than 100 MB")
missing = sorted(required - seen)
if missing:
    fail("missing required files: " + ", ".join(missing))
