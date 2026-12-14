# ERC Tools Server

Multithreaded HTTP server for ERC Tools authentication, collaboration data, and dynamic client updates.

## Setup

1. Install the MySQL ODBC 8 Unicode driver on the server.
2. Run `schema.sql` against MySQL.
3. Copy `server_config.example.json` to `server_config.json`, set the MySQL connection string, and configure the traffic data source.
4. Start the server. The default port is `8081`.
5. Check the ODBC driver name and database connection:

```powershell
.\ERC Tools Account Creator.exe --list-odbc-drivers
.\ERC Tools Account Creator.exe --config server_config.json --test-connection
```

The `DRIVER={...}` value in `server_config.json` must exactly match one of the installed 64-bit ODBC driver names shown by `--list-odbc-drivers`. If the list does not include a MySQL Unicode driver, install the 64-bit MySQL ODBC connector first. phpMyAdmin can work even when the Windows ODBC driver is missing.

6. Create user accounts with the Account Creator:

```powershell
.\ERC Tools Account Creator.exe server_config.json
```

Or provide the fields directly:

```powershell
.\ERC Tools Account Creator.exe --config server_config.json --username sam --display-name "Sam" --password "temporary-password" --position Administrator --pod "Pod 1"
```

Omit `--password` to enter it through the hidden console prompt instead of putting it in command history. Use a dedicated MySQL user for ERC Tools rather than the MySQL root account once the connection is working.

When running under Wine on Linux, ODBC can require extra Wine-side driver setup. To create the first account through phpMyAdmin or the MySQL CLI without ODBC, print a ready-to-run SQL statement:

```powershell
.\ERC Tools Account Creator.exe --print-sql --username sam --display-name "Sam" --position Administrator --pod "Pod 1"
```

Run the printed SQL against the `erc_tools` database.

This only bypasses ODBC for account creation. `ERC Tools Server.exe` still needs a working ODBC driver inside the Wine prefix for login, chat, notes, and update authentication.

7. Copy `updates\manifest.example.json` to `updates\manifest.json` when you are ready to publish updates.

## National Highways NTIS Event Data

The preferred online road source is the National Highways NTIS Event Data push feed. The receiver in `deploy/ntis_receiver.py` queues DATEX II event publications on disk, merges overlapping full-refresh partitions by stable record id, applies incremental lifecycle updates, and exposes a compact current snapshot on localhost. The ERC Tools Server polls that local snapshot and advances the client-facing source generation only when its contents change.

The receiver uses Python 3.11 or later to commit event bodies to SQLite before acknowledging delivery. As each event is applied, it commits the current incident state and discards the original body together. Small receipts with a SHA-256 fingerprint detect repeated deliveries. A Network Model notification commits its receipt and marks location resolutions for refresh. If the shared volume falls below its free-space or file-slot reserve, the receiver returns HTTP 503 until there is room for new publications.

The NTIS maintenance timer expires failed messages and deduplication receipts nightly using a five-day UTC window by default. Set **Failed Message Retention** in the ERC Tools Server panel to change the window. **Clear Older Failures** saves the window and requests the same job through `erc-ntis-history-request.path`. Maintenance discards old completed bodies and removes legacy folders and archive images once no pending message or retained failure needs them. Parser upgrades preserve the incident state and use subsequent feed updates. SQLite reuses freed space. Run `ntis_history.py` without `--apply` for a preview, or add `--days` to override the saved window for that run.

The receiver recreates the former public Traffic England Alerts contract. **Unplanned Only** contains current, confirmed, non-completed `INCIDENT` and `CONGESTION` records with a general-public presentation, public road identity, and display coordinates. **All Events** additionally includes the other Traffic England categories and preserves the former public-page exception for unconfirmed roadworks. Raw NTIS records remain in the stored snapshot with explicit eligibility flags, but the internal public endpoint never returns them to the map, side panel, or notification checks.

Event Data is change-driven, so a quiet feed does not invalidate the consolidated lifecycle cache or empty the public result. The endpoint exposes `sourceQuiet` after 10 minutes without a publication for monitoring, while retaining current records until a lifecycle update, full-refresh reconciliation, structured validity end, or the upper end of an unplanned event's public expected-clear band removes them. A full refresh replaces records at or before its publication time while preserving concurrent updates newer than the refresh, matching the NTIS subscriber reference implementation. `NTIS_EVENT_SNAPSHOT_MAX_AGE_SECONDS` changes the 600-second quietness threshold.

Sensor-derived `Fused Traffic Data` congestion is a rolling publication: NTIS assigns a new event id to replacement samples instead of ending the previous id. The receiver therefore uses the DATEX II network-location references as the stable identity, retains only the newest sample for each location, and expires samples after 10 minutes by default. The server settings panel can adjust this evidence-based compatibility window from 2 to 10 minutes while running; the receiver persists the selected value. `NTIS_FUSED_CONGESTION_MAX_AGE_SECONDS` supplies the initial default for a fresh receiver database.

Events whose public text does not contain a road number are tagged as source-unresolved and retained for diagnostics, but are not part of the Traffic England-compatible public result. The receiver also checks coordinates asynchronously against the National Highways Network Model Link layer and caches the result for seven days. This enrichment can refine ambiguous route names, including upgrading `A1` to `A1(M)` where the Network Model identifies the motorway section, but a failed auxiliary lookup no longer hides an otherwise valid public event. A genuine Network Model push publication invalidates the cached matches.

```json
{
  "ntisEventSnapshotUrl": "http://127.0.0.1:18080/internal/events",
  "ntisPollIntervalSeconds": 2
}
```

NTIS is the sole bundled source for National Highways incidents. If the receiver is unavailable, the server reports that failure instead of switching providers. Traffic Scotland remains a separate additive source.

## Accounts and 401 Responses

The client login calls `POST /api/auth/login`. An HTTP `401 Unauthorized` means the server rejected the login or bearer session. Common causes are:

- No row exists in the `users` table for that username.
- The password is wrong.
- The selected Position is higher than the account's allowed position.
- The selected Pod already has an active online session.
- The account is disabled.
- For non-login endpoints, the bearer token is missing, invalid, or expired.

Observer is a recognised position below ERC. An Observer can sign in without choosing a physical Pod; the server assigns a private session identifier instead. Until ERC Tools permissions are configured through the Hub, the desktop shows an Observer holding screen and the server rejects Observer requests for ERC Tools data and actions. Both the updated server and desktop binaries are required for this behaviour.

Use `ERC Tools Account Creator.exe` on the server side to create or update rows in `users`. It uses the same PBKDF2 password hashing as `ERC Tools Server.exe`.

## All Incidents read state

The desktop syncs read state through `POST /api/incidents/read-state`. The bearer session determines the account; the endpoint does not accept a target user. The server keeps each account's incident keys in `incident_read_state/` next to `globalSettingsPath`. Keep that private, writable directory with the server's persistent data when upgrading or moving the server. No database migration is required.

Read selections win when two PCs sync different copies. Recent state is retained for up to 30 days after a key was last synced (at most 4,096 keys per source). Both binaries need this version for cross-PC sync; an older or unreachable server does not stop the local read indicators from working.

## Publish the live Ubuntu server

Double-click **Publish ERC Tools Server.cmd** to build Release x64 with VS2022 and publish it to the live Ubuntu server. The launcher checks the SSH host key, tries PuTTY key/connection-sharing authentication, and otherwise reuses the literal SSH preset in the sibling Hub publisher if its host and user match. It reads only those defaults; it does not run the Hub publisher, prompt for a password, or create a plaintext password file.

The publisher expects the ERC Tools executable to be running under Wine from `/home/sam/Desktop/ERC Files/server` with the default config. It verifies the upload, keeps a timestamped executable backup, restarts only ERC Tools using the existing process's Wine and GNOME environment, and checks `/health`. A failed new start triggers rollback. If ERC Tools is already stopped, start it once from GNOME Terminal so the publisher can identify the process and use its display settings. The publish does not change the Wine prefix, database, server config, or NTIS receiver.

Run `"Publish ERC Tools Server.cmd" -BuildOnly` from Command Prompt for a local build, or `"Publish ERC Tools Server.cmd" -Preflight` for a read-only SSH and server check. Local builds and logs are under `artifacts/server-publish/`. Each live publish also leaves a publish log and a separate Wine server log in the Ubuntu server directory.

## Update Protocol

The client checks:

```text
GET /api/updates/manifest?version=<client-version>&platform=win-x64&position=<role>&pod=<pod>
Authorization: Bearer <token>
```

The server reads `manifest.json` on every request, so changing the manifest or files is live without restarting the server. Each file supports:

- `applyMode: "hot-reload"`: downloaded and applied while ERC Tools keeps running. Targets are relative to the ERC Tools local app-data cache.
- `applyMode: "restart"`: downloaded to a staging folder. The client prompts, exits, copies staged files into the install directory, then restarts.

Set `restartRequired` to `true` when any executable or DLL needs replacement.
