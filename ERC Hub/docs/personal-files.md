# Personal Files

Admin → P-Files is a confidential personnel registry for current and former employees. A file may link to one Hub account or remain independent for historical employment. Creating a file does not create, activate or change an account.

## Basis and scope

The design adapts the categories publicly documented in the [MOD personnel privacy notice](https://www.gov.uk/government/publications/ministry-of-defence-privacy-notice/mod-privacy-notice) and the records lifecycle principles in [MOD records management guidance](https://www.gov.uk/government/publications/jsp-441-defence-records-management-policy-and-procedures--2/records-management-policy), accessed 30 October 2026. It is an employee dossier adapted for ERC, not a claim to reproduce undocumented Army software or military-only processes.

The sixteen record sections cover joining, contracts, appointments and employment history, qualifications and training, performance, recognition, absence, pay and pensions, vetting, conduct, grievances, welfare, occupational health, property, correspondence and leaving. A free-text enclosure can record a decision, meeting, case, certificate, posting, change of terms or an action, with event, due and renewal dates. Top Enclosures remain prominent on the file cover.

## Access

Administrators have all three powers. Other non-Observer accounts require **View P-Files** or **Manage P-Files**. Manage includes standard viewing and permits amendments, documents, reviews, checklists and archive/restore. **Restricted P-Files** is an additional power and grants no access by itself. Employees do not receive access merely because a file links to their account.

Health, welfare, conduct, grievance, vetting and pay sections are always restricted. Other records and documents may be restricted explicitly. Restriction cannot be removed from an existing restricted record. Restricting a record also protects its earlier versions, linked documents, audit history, exports and action queue. Document replacements inherit their predecessor’s restriction.

Profiles contain optional contact and employment information. Detailed health, welfare, financial or conduct information belongs in its restricted record section. P-File contents are not indexed in general site search; the confidential registry and record book have their own searches.

## Records lifecycle

Amendments create immutable snapshots with an author, UTC timestamp, revision and reason. Optimistic revision checks prevent stale form overwrites. File-level writes serialize against the file row, and audit failures roll back the write. The change audit also records file access, version access, linked-record access, document downloads and exports.

Joining, periodic review and leaver checklists add open enclosures without asserting that any check has occurred. Reapplying a checklist preserves its existing items. Actions and expiry dates are gathered in the review queue. A completed renewal remains visible until its expiry is amended or it is marked Not Applicable/Withdrawn, so completing an action cannot hide an expiring qualification.

Archiving preserves the complete dossier and makes it read-only until restored. File reviews and retention reviews are separate dates. Retention is reviewed by authorised staff; there is no automatic destruction or assumed military retention period. A preservation hold prevents withdrawals. Withdrawing marks a record/document, preserves its content and records the reason. No permanent-delete endpoint is provided.

## Documents and exports

Documents use the existing shared attachment validator, MIME/signature checks and random storage filenames, with 20 MB per document and up to 10 per upload. Storage defaults to `storage/personal-files`, outside the public web root; an alternative may be configured at `personal_files.storage_path`. The directory and files must be owned by the PHP worker, with 0700/0600 permissions. No document has a public URL. Every download rechecks current file/record permissions and SHA-256 integrity. Earlier document versions are retained.

Print produces an A4 dossier suitable for browser Save PDF. Record export downloads structured JSON including visible record versions. Download File creates a ZIP with the same dossier data and every permitted document version (250 MB total limit); its temporary archive is removed after streaming. All exports enforce the caller’s current powers and are audited.

Linked Hub Records reads source data only where the caller already has the corresponding module power. Published appraisals, leave request summaries, reading assignments and dated Rota appointments remain authoritative in their existing modules. Private appraisal drafts are excluded. It does not alter leave balances, payroll, accounts, appraisals, training or Rota assignments.
