# ERC Hub

ERC Hub is the workplace management portal that sits alongside ERC Tools and reuses its MySQL user accounts.

## What is included

- Shared ERC Tools login with the existing PBKDF2-SHA256 password records.
- An Administrator-only Account Creator for shared ERC Tools/Hub logins, with safe create/update modes, generated passwords, active-state control, default leave entitlement and credential-free auditing.
- Server-enforced, capability-based rota editing; Administrators retain the protected built-in baseline and every lower position starts without management powers.
- Month navigation, automatically updating day/night coverage totals, published/draft states and an optional one-click whole-month fit view.
- Authenticated live rota updates for everyone viewing the same month, with automatic reconnects.
- Tools → Event Calendar provides shared Month, Week and Agenda views, category colours, search/status filters, all-day and timed multi-day events, daily/weekly/monthly/yearly repeat schedules, duplication, history, recoverable deletion, printing and authenticated `.ics` export. Everyone can view; only Administrators and accounts granted Manage Event Calendar can write. Observers need an explicit read-only module grant. The calendar reuses the Rota's responsive horizontal-navigation system and remembers its layout preferences per account.
- Calendar managers who can also edit the Rota can link events to Day Settings from either module. The same event record drives every linked occurrence: edits, date moves, cancellations, deletion/restoration and category colours update live without overwriting daily notes, holidays, shifts or supplementary Notes rows. Links are audited through the existing Rota revision/stream, with one bounded event read per visible month rather than per-day queries.
- JavaScript paint mode, pointer-drag filling, keyboard navigation and instant saves, plus rectangular multi-cell copy/paste with atomic grouped undo and redo.
- Full shift, formatted daily-note, formatted text-only rota-cell, publication and team-management overlays.
- Rota editors can drag the grip along the bottom of a Day details/Notes row label to save its height for that month. Arrow keys adjust; Home or double-click restores automatic sizing. The saved sizes are shared by classic/sticky layouts and scale with Fit Month.
- Saved Day (D), Night (N) and Leave (L) shifts also have the shared Increase/Deduct tracked-hours controls without requiring CS/SS. Changes are explicit, can use a company or colleague balance, and use the existing approval/effective-date rules. Switching between D/N/L retains their hours; clearing the shift, using text or choosing another shift type cancels them. Existing DO/Extra/CS/SS links stay independent.
- Rota deductions and administrator reductions may cross zero: −3h means the person owes the company/colleague 3h. The same signed ledger drives personal and all-account balances; pending changes remain approval-gated, future changes stay scheduled, and the Rota previews the resulting debt. Ordinary repayment entries still validate against hours actually owed.
- The Hours Tracker's administrator audit trail includes manual adjustments and the original Rota hours events (increases, deductions, replacements and removals), with actor, recorded time and effective Rota date. It reuses existing Rota audit history, including earlier entries, without creating duplicate audit records or granting audit access to balance-only viewers.
- Ctrl+K / the search icon opens shared Hub search, with a bounded internal scroller, real navigation shortcuts and permission-scoped content matches across Hub modules. Search queries are debounced/cancellable read-only requests; private chats, personal assignments, drafts, Observer grants and IT ownership stay scoped. Results have per-source pagination, contextual links and record highlighting. Older chat matches use the same message renderer around the matched message without marking unseen latest messages read; select Latest messages to return to the live thread. Search never indexes passwords, correct answers or private appraisal notes.
- Existing rota-only people can be linked or relinked to active ERC accounts from the team overlay, while their saved rota entries and position history remain intact. Effective-dated position moves can be cancelled explicitly, and returning someone to their original position on the same date collapses the move instead of creating false history.
- Shift codes for days, nights, leave, sickness, absence, days owed, training, compassionate leave, appointments, day/night vacancies and rest days.
- Date-level England Bank Holidays plus administrator-selected custom day colours, both editable in the day overlay.
- A compositor-native horizontal scrollbar for the sticky rota, with its fixed team rail and live date-header synchronisation preserved.
- Confirmation, extra-duty, shift-swap, pattern-change and awaiting-reply markers.
- Responsive overview, team, tools and account foundation pages.
- Login throttling, CSRF protection, secure session cookies where HTTPS is available, role checks, prepared SQL and an audit log.
- A private 12-hour session store that is independent of the server's shorter default PHP cleanup window.
- Separate “Sign out” (this device) and “Sign out everywhere” controls. Account-wide sign-out revokes all older Hub sessions; open pages return to sign-in through live streams or five-second status checks. Deliberate sign-out discards private drafts; inactivity expiry remains device-specific, with its existing draft recovery.
- Private Messages shows live, automatically detected Online/Offline status in conversations, chat headers and the recipient picker. Existing Hub session checks provide throttled, per-device connectivity heartbeats without extending idle time. Lost connections expire after 45 seconds; blocked users and unauthorised Observers cannot obtain presence, and status-only updates preserve chat/media/draft nodes and honour reduced-motion settings.
- A reusable Test Centre question bank, configurable timed tests, assignments, attempts and auditable results.
- A Resources → Training reading list scoped to each account, with dated reading history, per-item due dates and optional reread periods. The Admin → Training area is controlled by the Manage training power and can maintain materials, assign staff, correct dates and link spreadsheet identities.
- Server-authoritative test expiry, autosaved answers, shuffled snapshots and layered fullscreen/focus/clipboard/duplicate-tab integrity monitoring.
- A private graded appraisal system in Resources with configurable grades and criteria, manager drafts, employee comments and acknowledgement, objectives, lifecycle history, notifications, and printable/PDF summaries. Historical records keep grade and criterion snapshots when the framework later changes.
- In-app notifications for private messages, tests, leave, workplace announcements and IT fault activity.
- Administrator-only custom reminders under Admin → Accounts: target one active account, choose a start and inclusive stop date, and send once or repeat daily, weekly, monthly or every N days through the existing notification inbox. Start from a rota cell or Day Settings to prefill a linked reminder; its notification opens the relevant rota date. Current schedules can be edited, paused, resumed, cancelled or permanently deleted; a minute scheduler skips missed repeats rather than flooding the recipient.
- SQL-backed annual leave entitlements (28-day default), working-day calculations and approval history.
- Tools → SenTryp → Tracker shows whether each linked trip has position data and the last position time from SenTryp in UK time. A failed status check is separate from a trip with no positions. The Hub caches status and timestamps only; the Track button opens the original map.
- Transactional leave approval, including requester-accepted conditional approvals: balance changes, notifications and linked rota Leave entries succeed or fail together.
- Safe approved-leave cancellation that returns entitlement and restores untouched previous rota cells.
- Opt-in sick-leave tracking on Sick (S) rota cells, counted once per person/date within their local-time annual renewal period (calendar year when no renewal is configured). Leave shows personal usage and counted dates; authorised leave-balance managers see per-account totals. Future dates are scheduled, not used; changing, clearing, text replacement and undo/redo stay transactional. Sick days never reduce annual leave, and old S entries are not silently backfilled.
- A capability-gated Admin Panel for tests, scalable question-bank management, assignment-history resets, leave review, individual adjustments, annual 28-day replenishment, Calls and position/user powers.
- Administrator-controlled effective-power overrides for accounts below Administrator, including the ability to remove and later restore powers inherited from a position.
- An all-staff monthly Official Notice Board with categories, priorities, pinned posts, expiry, selectable required readers, explicit per-user acknowledgement, required-reader-only replies, moderated archiving and a latest-notices Overview digest.
- A shared live Call Log with streamlined incoming-call capture, caller details, categories, priorities, ownership, due follow-ups, overdue flags, outcomes, notes, notifications and immutable history.
- A complete IT fault log with references, triage priorities, assignment, status and resolution workflows, comments and immutable history.
- Shared, animated Select / Select all controls for Call and IT logs, with permission-checked bulk Follow-up / Progress changes, selected-only printing and recoverable manager deletion. Selections follow the current filters and reject stale edits atomically.
- Printable browser and downloadable PDF summaries for the monthly Call Log, IT Fault Log and Threat Level Log.
- A shared Trello-style wording-template board with inline card/category creation, a single horizontally pannable lane, persistent drag-and-drop ordering, categories, tags, colours, favourites, fillable placeholders, one-click copying, duplication, archive/restore, ownership controls and recoverable version history.
- Private one-to-one messaging with recipient search, unread counters, conversation notifications, read receipts, sender-controlled message deletion, per-user chat clearing, near-real-time updates and private JPEG/PNG/GIF/WebP attachments that expire automatically.
- A reconciled, month-based Brew Fund ledger with structured money-effect columns, live cross-session updates, scenario-led quick entry, receipt and purchase tracking, monthly contributions, administrator-verified physical tin counts, variance history and a single transferable manager write key.
- Lightweight authenticated live updates across the Test Centre dashboard, Leave, Notice Board, Call Log and Brew Fund, with open forms protected from refreshes and active test attempts deliberately isolated.
- AG Lockdown branding used consistently as the portal favicon and home-screen icon.
- Administrator-only interactive site edit mode with in-place text editing, navigation links draggable within or between sidebar groups, touch-friendly move controls, global persistence and an immutable change audit.
- Resources and Tools landing pages generated from their live submenu contents, using one consistent module-card format and saved ordering.
- Interactive menu creation and removal inside site edit mode, including custom destinations, submenu placement, reversible built-in hiding and protected essential navigation.
- Persistent 80–140% menu sizing controls that scale a selected menu, submenu, icon, label, spacing and badge together.
- Persistent 80–200% sizing for PHP/database-generated module text, selectable directly on the live page in Edit Site mode.
- Administrator-controlled Private Message image settings for upload availability, file-size limits and retention, plus an audited emergency action that permanently removes every stored chat image without deleting message text.

## Project layout

Admin → P-Files provides confidential employee dossiers with sixteen record sections, versioned amendments, private document versions, joining/review/leaver checklists, review and renewal queues, preservation holds, archive/restore, linked Hub records and audited print/ZIP exports. Access is controlled by View P-Files, Manage P-Files and the additional Restricted P-Files power. See [Personal Files](docs/personal-files.md).

Admin → Shifts assigns Office (9h, Monday–Friday) or Shift Work (12h, working dates on the Rota) to each account. It sits beside Powers and requires Manage Employee Shifts. Leave previews and submissions share the same working-day calculation; pending corrections are explicit and audited. See [Employee Shifts](docs/employee-shifts.md).

```text
config/          Example runtime configuration (the live secret stays in /etc)
database/        Idempotent MariaDB schema and shift-type seed data
deploy/          One-click publisher and server deployment support
public/          Web root, front controller, CSS and JavaScript
src/             Authentication, database and rota domain code
views/           PHP page templates and overlays
```

## Local development

1. Copy `config/config.example.php` to `config/config.php` and set a local MySQL account.
2. Apply `database/schema.sql` to the existing `erc_tools` database. The bundled reading-list import seeds once when Training is first opened; only exact, unique account-name matches are linked automatically, and other historic names remain visible in Admin → Training for confirmation.
   The Countries register similarly seeds the country-profiles workbook once. The `country list to names` sheet determines the 249 master names, allocations and check dates; staff-sheet dates are reconciled through an explicit alias list. Three conflicting source-sheet allocations remain flagged for manager review. To rebuild the private seed from a newer workbook, run `deploy/build-country-import.py WORKBOOK database/imports/country-profiles-2026.json` before the first import; publishing a changed seed does not overwrite existing Hub edits.
3. Run `php -S 127.0.0.1:8080 -t public public/index.php` from this folder.
4. Open `http://127.0.0.1:8080`.

`config/config.php` is ignored by Git. Never commit a live database password.

## Schematic drawing uploads

The Schematic Viewer accepts individual PNGs up to 8 MB and DXFs up to 30 MB. DXFs are rendered on the Hub server from model space or the first drawable paper-space layout. Drawings that depend on separately linked images or references can be exported to PNG before upload.

To provision DXF rendering on the Linux Hub host, create a virtual environment using `python3 -m venv /opt/erc-hub-dxf` and install the dependencies with `/opt/erc-hub-dxf/bin/python -m pip install -r src/schematic-dxf/requirements.txt`. Make the environment readable and executable by PHP-FPM. For a different virtual environment, set `schematics.dxf_python` in the private Hub configuration to the full path of its Python executable. PNG and ZIP upload work independently of the renderer.

## Shared section tabs

Include `views/_section-tabs.php` when a Hub page has sections with their own URLs. Set `$sectionTabs` with a navigation `label`, the `current` section key and `items` keyed by section. Each item needs a `label` and a Hub `href`. The shared component supplies the tab outlines, current-page styling and keyboard focus ring. Brew Fund shows how to keep a selected month in the section links.

For views updated in place, set `mode` to `tablist`, pass the panel ID as `controls` and give each item an `id`. Arrow keys, Home and End move focus. Enter and Space activate the focused button. Set `mode` to `group` for a section switch with pressed buttons. Either button mode accepts `data` on the group and its items for module hooks. Countries shows how to update selection and content together when a request succeeds.

## Shared text-colour controls

Text-formatting controls use `views/_colour-palette.php`: twelve standard-colour swatches and a **Custom colour…** picker. Daily Tasks, Calendar title/description formatting, Rota cell/daily-note text and Notice Board announcement/sticky text share this component. Backgrounds, category colours, themes and account identity controls keep their own purpose-specific pickers.

For an existing colour field, include `views/_text-colour-palette-template.php` once in the view, add `data-text-colour` and an informative `aria-label` to its native `input[type="color"]`, and keep its existing name and handlers. `ERCHub.refreshColourPalettes(container)` enhances new controls and synchronises programmatically assigned values/disabled states; normal input, change, form reset, dialog opening and live-render events are handled centrally. Use a non-label wrapper around the input, since enhancement adds a separate button. Rich-text editors can pass `{ selection: ERCHub.textFormatting.selection(surface) }` to `ERCHub.textColourInput(input, options)` to retain selected words and pending typing styles. Do not add per-module swatch lists or duplicate palette handlers.

## Live deployment

The live source is installed in `/var/www/erc`, the private configuration in `/etc/erc-hub/config.php`, and Nginx serves it only through `https://www.erchub.co.uk` and `https://erchub.co.uk`. Nginx rejects raw-IP and unknown-host website requests on both HTTP and HTTPS. phpMyAdmin is available only from the server loopback at `http://127.0.0.1/phpmyadmin/`, intended for an SSH local-port forward; neither the public IP nor the ERC Hub domain exposes it. PHP-FPM runs the application and connects to MariaDB through a dedicated least-privilege account.

After the one-time server publisher setup, double-click `Publish ERC Hub.cmd` in this folder. It checks the JavaScript, creates a checksummed release, uploads it through the saved PuTTY session, backs up the live site and database, applies the schema, publishes the files, reloads the services and runs a health check. The SSH password is held only in a locked temporary file and deleted when the run finishes.

Both `erchub.co.uk` and `www.erchub.co.uk` use a Let's Encrypt certificate with automatic renewal. Workplace sign-ins, test traffic and all other portal activity are encrypted over HTTPS. Browser anti-cheat remains a deterrence and audit layer; no ordinary website can control a second device or provide the guarantees of a managed lockdown browser.
