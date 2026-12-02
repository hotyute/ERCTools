# Completed Rota History Import

## Final outcome — 6 November 2026

**Imported live and independently verified. No outstanding import work remains. Do not reapply the old drafts.**

- Scope: January 2025-April 2026. Added 2,361 shifts, 309 text cells, 37 day notes; preserved all 54 existing entries exactly. All 2,724 resulting source cells reconciled after commit. Total staff remains16; John4398 and Tony4394 reused with51 additional dated cover periods. No duplicate Stewart staff record was created.
- Source SHA remains `eea1f91acd58fbaf58d8100c8e89612f61e59147714c415d0dbe6415021bbe28`. Final payload SHA `3a8d5fe1e8c5adc4c3e7a1324fcdf985ba64babe8db953466d9b7563fd46cea3`.
- Durable final manifest `database/imports/rota-history-2025-2026.json`; dated review `database/imports/rota-history-2025-2026-review.json`; actual verification/backup record `database/imports/rota-history-2025-2026-result.json`.
- Live marker `rota_history_jan2025_apr2026_v1` committed with exact payload hash. Subsequent dry-run reported already_imported. Origin health returned `ok:true`.
- Full database backup taken immediately before apply: `/var/backups/erc-hub/rota-history-20261106-1793977179/before-import.sql`, 9,883,746bytes, SHA `8ffc692fab8455b30ab14f11076f645f770f24f4327198fa695bbe81cad708a7`.
- Final reviewed server directory `/home/sam/.erc-hub-upload/rota-history-approved-1793976973`, including hashed helpers, manifest, baseline snapshot, dry-run/apply/verification/idempotence/health results. Read-only verifier `deploy/server/verify-rota-history-import.php` succeeded on the actual committed database.
- All existing/current staff rows and original assignment IDs preserved; all cells outside the period and all private notes, hours/leave/sick accounting and notifications protected in-transaction. No schema/application deployment needed.

User's final answers were applied:
1. One former James throughout2025, separate from James Matt. Former person is consistently James R, with no account link.
2. User questioned DO. Direct raw workbook and rendered source confirm April26!L20 is DO under Friday10April on James's row. Preserve the new rota's existing D; no authorised overwrite. Source rendering `april-2026-source.png` available.
3. Stewart's position vacant until25April2025, Stewart from26April. Merge the STEW supplementary source line into existing position213, replacing only source vacancy placeholders on26-27; preserve earlier visit/times as text/notes. No extra historical staff created.
4. Jon covered16-19Nov2025 on the later Nick row; keep cover as text. Position207 stays vacant through19Nov; Nick from20Nov. Existing literal Nx2 remains text.
5. Stuart A owns19-21Nov2025; position245 assigned Stuart A from19Nov. Earlier Jon/Lenny markers and L11-13 kept literal on the vacancy, avoiding unconfirmed occupant attribution. Valid XX18Nov preserved.
6. User directs XX11-20Apr2026 on Jon's vacated position. Six recorded D/N cells became day/night vacancies with source notes retained; blank rest dates unchanged. No Samuel/Sam occupant assignment there.
7. Own-month sheet wins over conflicting carryover columns.

Tests passed after revisions: four source/parser attribution checks with actual workbook, guarded transaction/rollback/baseline/history/idempotence tests, full actual-schema native MariaDB rehearsal, restricted-account live dry-run with pinned counts, atomic apply with in-transaction checks, independent read-only full post-commit source/owner/staff verification and marker check. Workbook unchanged.

The preparation notes below are historical and superseded by this completed outcome.

## Latest checkpoint (6 November, after full native rehearsal)

**Nothing imported live. Required user answers remain pending.** The complete candidate is `review-preview.json`, built from read-only source plus `review-draft.json` and `live-before.json`. Its `review_status` is `draft`, deliberately rejected by `deploy/server/run-rota-history-import.php` even in its live dry-run mode. Do not clear pending choices or approve placeholder occupants without actual answers.

Latest code/tests:
- `deploy/build-rota-history-import.py` now has `--snapshot`, `--review`, and explicit `--allow-unresolved-preview`; default refuses to build a reviewed manifest with unanswered questions. It preserves April Leroy boolean confirmations even though the row below is also the STEW line. Optional `april_training_notes=leroy` merges pre-25-April notes onto Leroy, retaining provenance.
- `RotaHistoryImport.php` now checks projected ownership during dry run, rejects gaps/overlaps and working shifts on vacant assignments, and validates real dates for all periods. Existing IDs/current root staff and all data outside the period remain protected. Protected queries use actual composite keys (hours deductions, sick ledger, entitlements, cancellations).
- `RotaWorkbookImport::splice(..., true)` allows intentional gaps; fixed it so identical occupants are merged only when adjacent, never across a gap.
- Local source parser tests (3 new + 5 old) and guarded importer tests pass. Includes real source extraction, time parsing, pending flags, literal unknowns, no workbook writes, read-only previews, exact baseline mismatch rejection, rollback on audit failure, approved override, history/date ownership, temporary reuse, and idempotence.
- Native MariaDB test of small fixture passed using 20 connection-private copies of actual live schemas/data. Native full 2,729-cell candidate rehearsal also passed: `full-native-result.json`. This was ONLY temporary tables, with zero persistent rows written. Native full rehearsal directory `/home/sam/.erc-hub-upload/rota-history-full-rehearsal-1793974711`. Rehearsed draft: 2,369 shifts + 306 text cells added, all 54 current cells preserved, 37 day notes, 10 history positions, 51 disjoint existing John/Tony cover periods, one bounded Stewart training row. These counts may change when answers arrive.
- Live read-only verification after rehearsal saved to `live-after-rehearsal.json`; staff/assignments/54 entries unchanged, import markers empty. Source workbook SHA unchanged.

All SEVEN pending question topics (async tools already sent; wait for real answers):
1. Whether early Jan-Apr 2025 James and Aug-Dec 2025 James are one former James or two, both separate from James Matt.
2. James Matt 10 Apr 2026: live D vs workbook DO.
3. April 2025 STEW line's pre-25-April visit/times: Stewart training/cover or Leroy's shift notes.
4. Later Nick row, 16-19 Nov 2025: Nick or Jon covering (JON marker Nov15, nick markers Nov20/23).
5. Later Stuart A row, Nov19-21 2025 and his actual start: Lenny marker Nov17, XXXX Nov18, D/N19-21, JON marker25, D/N26-29. Also L11-13 after Jon marker9. Candidate placeholders are deliberately unapproved; get enough answer to attribute all these shifts.
6. Jon's former row, N11-12 Apr2026: user can identify cover or accept unlinked `Unidentified Cover`. Candidate name flagged pending. Named Samuel cover on17-20 April maps Sam user1 based on source notes; office Sam starts23Apr.
7. Own-month vs adjacent-month carryover precedence. `spillover-review.json` records28 raw differences (mostly spelling/flags/labels); four explicit shift-type conflicts: Ian30Jun25 own D/carry C, office31Oct25 own XXX/carry D, former James row5Jan26 own XX/carry D, Lenny5Jan26 own A/carry XXX. Own-month extraction currently wins; this remains a pending choice. Don't silently import stale carryover shifts or placeholders.

`review-draft.json` is the single dated-occupant config to revise with real answers. `choices` values supported: james_identities one_former_james/two_former_jameses; april_10_conflict workbook_do/keep_current_d; april_training_notes stewart/leroy; nick_november_cover nick/jon; carryover_policy own_month/individual_corrections. Last two freeform identity topics need explicit timeline edits too. Remove the matching `people.*.pending` markers only after resolving their actual identities. Mark approved only when every topic and placeholder has resolved. Rebuild manifest without --allow-unresolved-preview, run local/native rehearsal again if source/timeline changed, fresh read-only snapshot check, full DB backup and guarded atomic apply, then reconciliation/live verification. No schema or application file deployment is needed.

Full native rehearsal command is in `full-native-preflight.sh`, but paths/hashes are a snapshot. Use a fresh upload directory and strict SHA checks for any final manifest/helper revisions. Web database account intentionally lacks CREATE TEMPORARY TABLES; native preflight uses deployment account and shadows all 20 importer tables before running. Actual import runner uses the restricted web config. Full DB backup still required immediately before actual apply.

User requests January 2025-April 2026 from `C:/Users/hotyu/OneDrive/test/August 2024 - December 2026.xlsx`, reusing existing temporary John/Tony staff. Ask discrepancies as questions (async tool). Do not overwrite existing work without a specifically answered conflict. Source remains read-only.

Workspace: `C:/Users/hotyu/source/repos/ERC Tools/ERC Hub`. Environment cwd is sibling ERC Tools; apply_patch paths use `../ERC Hub/...`. Windows PowerShell, unrestricted, approval never; no subagents allowed unless user asks.

Source SHA256 `eea1f91acd58fbaf58d8100c8e89612f61e59147714c415d0dbe6415021bbe28`. Same unchanged workbook as older prepared 2026 migration. That older migration was NEVER applied (live marker list empty). Existing `database/imports/rota-history-2026.json` contains reviewed Jan-Apr 2026 plus Nat May-Jun; current draft uses ONLY Jan-Apr 2026.

Live snapshot `live-before.json` was retrieved read-only via uploaded `deploy/server/inspect-rota-history.php`, with sudo/config; contains 16 staff, 33 assignments, 54 shifts Jan-Apr 2026; no 2025 shifts, no text/day notes, no import markers. Audit in scope only four day-row resizing events. Existing cells match reviewed source types except staff 4 James Matt, 2026-04-10, current D vs source DO.

Staff IDs: Sam 1/user1; Leroy3/user3; position4 currently Vacant from Nov6 (James user4 until Nov5); Stewart41/user11; Nick207/user6; Jeff's old position213 Vacant from Oct16 (user5 before); position221 Vacant now (Marlon Aug8-Sep13; baseline vacant Nov2023-Aug7); Daz/Mick position230/user9; position232 now Gary user12 from Oct28 (Jon/user7 until Sep11); position245 Marlon/user8 from Sep14, vacant before; inactive Shandy3572/user7 NOT the historical position; Tony temporary4394, John temporary4398, both existing and active with later cover periods. Extra vacant4415/4419 etc do not use for old source. JohnN account14 is NOT to be linked automatically; reuse John4398. Inactive users James Matt user4, Jeff Hall user5, Shandy user7 exist and can remain linked in histories.

Prior accepted mapping retained: Stewart N=current Stewart; Stuart A separate former person; Nat occupies position245 from Feb26 2026; Jon's row221 retains literal `nat` text without changing occupant to Nat. Other former people Stef/Ryan/Ian/Daz/Lenny need unlinked historical names, no new accounts.

User answered first two questions:
- 2025 James(es) are NOT James Matt. User wording: "They are not the same person as James Matt, no. 2 different James' all together. James 19/9 (The 19/9 is when he moved to a different position and then Jon came in and took his previous position). You will notice on the old system that he uses a '/' or a '\\' along with a text entry to indicate the transition change."
- Time-only unnamed office row was Ian; additional XX row vacant. Tony's `05:30 17:30 /E` can become Day shifts; preserve times in notes and Extra Duty flag. Draft also parses Ian's two-time work entries as Day with times retained; single time entries remain literal text.

REQUIRED questions currently pending (second async call):
1. Are all 2025 James entries ONE former James separate from James Matt, or are Jan-Apr James and Aug-Dec James TWO former Jameses (plus Matt)? Explicit choices sent. Need answer before final identities.
2. 10 April 2026 James Matt current D vs source DO: use workbook DO or keep current D? Need answer before applying update.

Potential additional discrepancy needing question: April25 has separate row5 `STEW` below Leroy, containing early-month VISIT/time notes then D/N late month. Is entire row Stewart training/cover or do early entries belong to Leroy's notes until Stewart's start? Current draft treats it as separate `stewart_training` historical row; do NOT finalize that assumption without resolving source ownership. Renders `april-2025.png`, `september-2025.png` available. User says slash/backslash marks transition; actual cell diagonal flags = 0 and drawings all empty XML, so evidence is row-label slashes and in-grid name markers.

Read tools/support:
- profile-history.py -> source-profile.json full source cell values/styles/labels (openpyxl read-only usage, no workbook writes).
- analyse-source.py -> source-rows.txt human summaries all 16 months.
- check-formulas.py -> formulas.json. NO formulas. Numeric-looking 1 under shift cells are booleans True, so old confirmed logic remains correct. Literal 1s only in counts/header rows, not confirmation cells.
- inspect-transitions.py -> source-transitions.json empty (no diagonal cell border lines).
- Artifact Tool rendering used original older `runtime/rota-import-2026-20261014/inspect-rota.mjs --render`. Existing node_modules junction there points to bundled runtime, no installs needed.

Current code added/edited (NOT DEPLOYED/APPLIED):
- `deploy/build-rota-history-import.py`: draft extraction with explicit 2025 layouts, verified all calendar dates AND weekday headers (date row varies 1/2/3), calls legacy parser, normalizes SC->CS, pending A/?, A->NAW (old A inactive, NAW active same meaning), keeps unknown literals, parses Tony/Ian paired working times as D, keeps source notes and confirmation booleans. Uncoloured XXX vacancies in Jan-Mar25 are kept literal text, not guessed day/night. Reuses old reviewed 2026 cells/notes, selecting Jan-Apr only. Outputs draft-extraction.json: 2,729 cells, 37 day notes, before any correction to Stewart row ownership. 16 month counts logged. NOTE May25 row22 is John, not a 10th main row; filtered out of main. Jan-Mar/Jun have only nine normal rows, source last row20 Ian maps position4; extra office vacant row from April maps Sam1.
- `deploy/server/RotaWorkbookImport.php`: only changed static splice() to accept third bool `$allowGaps=false`; old callers unchanged. If true allows intentional gaps but still rejects overlaps and retains original assignment IDs. Reuse common splicing in new class.
- `deploy/server/RotaHistoryImport.php`: ~300 lines general guarded importer run(manifest,apply,payloadHash). PHP lint PASSED, not tested yet. Locks DB + scoped rows, validates staff/assignment/cell baselines, preserves existing shifts/text/day edits and intentional clears except explicit approved override; inserts bounded dated histories, reuses existing temporary staff by adding disjoint periods, supports extra historical row definitions; no hours/leave/notifications hooks; audits monthly. Verifies original staff untouched, existing cells unchanged except exact approved type/display change, outside data/occupants untouched, old assignment IDs survive, no overlap, imported data reads back. Idempotent marker `rota_history_jan2025_apr2026_v1`. NOT SAFE TO APPLY YET: no final reviewed manifest and needs SQLite/native MySQL tests. Source digest fields must use raw entries WITHOUT extra `type_code` field (snapshot entries currently includes that join alias).
- `deploy/server/inspect-rota-history.php`: read-only snapshot helper uploaded in review directory. Nothing applied live.

Timeline shape to review/finalize from source:
- Main slots: [3,221,230,232,41,207,213,245,4,1]. Rows Jan-Mar25 [4,6,8,10,12,14,16,18,20] (no Sam extra row). April25 [4,6,8,10,12,14,16,18,20,22]. May only nine (row22 John). June nine. July/Aug ten same list. Sep-Dec rows [5,7,9,11,13,15,17,19,21,23].
- Leroy always slot3.
- slot221 Vacant Jan-Mar25, Stef early Apr, Jon from late Apr/May-Jul, James Aug-Sep18, Jon from explicit Sep19 through Mar7 2026, Vacant Mar8-Apr30. Source Sept16 JON marker may be training/cover; user explicitly said Sep19 move.
- slot230 Daz until Mar22 2026; vacant Mar23-24; Mick Mar25 onward (previous approved source mapping).
- slot232 vacant early25, legacy James from Sep19 until leaving Dec (source Dec4 LEAVING, later name markers), vacant Jan26, Jon Feb1 onward (prior reviewed mapping).
- slot41 Stef Jan-Mar25, Ryan/Stef April (Ryan gave notice Apr2; vacancy blocks from Apr5; Stef marker Apr20), Stef May, Stewart June onward.
- slot207 Ryan Jan-Mar25, vacant Apr-Jul, Jeff Aug-Sep/earlyOct, vacancy until Nick arrives Nov25, Nick Dec25 onward.
- slot213 legacy James Jan-Mar/earlyApr, vacancy, Stewart lateApr-May, Stef Jun-Sep/earlyOct, Jeff Nov onward.
- slot245 vacant through July25, Ryan from lateJuly until Oct4 LeftAG marker; vacancy then Stuart A November onward, Stuart A through Feb25 2026, Nat Feb26-Apr30.
- slot4 Ian Jan-Oct25 (office row), then vacancy/Lenny November, Lenny until Jan22 2026, vacant Jan23-Mar21, James Matt Mar22 onward (prior approved 2026 mapping).
- slot1 additional vacant office row from April25, vacant through Apr22 2026, Sam Apr23 onward. Source absent Jan-Mar25; consider intentional gap vs empty vacant row, no outside changes.
- Need exact late2025 transitions extracted from raw source, not guesses; use name markers and first vacancy dates. Existing DB future timelines May-Nov2026 must remain unchanged.

Deployment established authorization and tools:
`deploy/Publish-ErcHub.ps1` contains PresetPassword; read into `$publishPassword` with regex NEVER print it. plink/pscp `-batch -load sesh -l sam -pw $publishPassword` server sam@213.254.181.35. Root via `$publishPassword | plink ... "sudo -Sk -p '' -- /bin/bash SCRIPT"`. Runtime root `/var/www/erc`; web DB config `/etc/erc-hub/config.php`, web account DML only (NO create temp tables). Native preflight temp-table testing must use deployment DB account parsed from `/home/sam/Desktop/ERC Files/server/server_config.json`, as existing helper deploy/server/verify-sentryp-trip-data.php does. Full DB backup via existing deploy/server/apply-schema.php or clone its mariadb-dump routine; current task needs NO schema changes. Before apply: reviewed dry-run, backup, strict payload/helper hashes, flock publisher lock, atomic transaction, reconciliation, verify original workbook hash and protected outside state. Don't import via ordinary rota API (would change modern hours/sickness/notifications).

Read-only review upload path stored in functions store `rotaHistoryReviewUpload`; exact directory on server exists with inspect script. `live-before.json` is initial read-only baseline; refresh immediately before reviewed apply, and stop if period cells changed.

Runtime paths: Node `C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/bin/node.exe`; Python analogous `.../python/python.exe`; PHP `D:/Tools/php-8.5.11/php.exe`; Playwright bundled node_modules, Chrome `C:/Program Files/Google/Chrome/Application/chrome.exe`.

All prior stripe/UI requests are COMPLETE and live. Latest stripe algorithm keeps DO white (32%) by type_code override; other light shifts 10% darker same hue; dark shifts white32%, plain text no halo. Don't redo prior work. Git parent has unrelated C++ changes; do not touch them.
