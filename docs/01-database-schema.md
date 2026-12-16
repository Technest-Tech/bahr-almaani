# 01 — Database Schema

PostgreSQL 16. All tables have `id` (bigint identity), `created_at`, `updated_at` unless noted.
Soft deletes (`deleted_at`) only where marked. All money as `decimal(12,2)`, all timestamps as `timestamptz`.

## ERD (core entities)

```mermaid
erDiagram
    users ||--o{ translator_language_pairs : "has"
    users ||--o{ projects : "creates (PM)"
    users ||--o{ assignments : "works (translator)"
    languages ||--o{ translator_language_pairs : ""
    languages ||--o{ projects : "source/target"
    clients ||--o{ projects : "orders"
    projects ||--o{ project_files : "contains"
    projects ||--o{ assignments : "assigned via"
    projects ||--o{ status_transitions : "history"
    projects }o--|| letterhead_templates : "letterhead"
    projects }o--o{ letterhead_templates : "stamps (project_stamps)"
    users ||--o{ status_transitions : "acts"
    users ||--o{ report_exports : "requests"

    projects {
        bigint id PK
        string code UK "BM-2026-00001"
        bigint client_id FK
        string title
        bigint source_language_id FK
        bigint target_language_id FK
        string country_code
        string priority "normal|urgent|critical"
        string status "state machine"
        timestamptz deadline_at
        bigint created_by FK
    }
    assignments {
        bigint id PK
        bigint project_id FK
        bigint translator_id FK
        string status "active|delivered|withdrawn"
        timestamptz claimed_at
        timestamptz delivered_at
        int work_seconds
    }
    project_files {
        bigint id PK
        bigint project_id FK
        string category "source|reference|deliverable|final"
        int word_count
        int page_count
        string count_status
    }
```

## Tables

### users
| Column | Type | Notes |
|---|---|---|
| name | varchar(150) | |
| email | varchar(190) | unique |
| phone | varchar(30) | nullable |
| password | varchar | bcrypt |
| status | varchar(20) | `active` / `suspended` — suspension takes effect immediately (token check) |
| locale | varchar(5) | default `ar` |
| monthly_word_target | int | nullable — reporting target for translators only. **Not** a pay figure |
| last_login_at | timestamptz | nullable |
| deleted_at | timestamptz | soft delete |

Roles & permissions via **spatie/laravel-permission** tables (`roles`, `permissions`, `model_has_roles`, …).
Seeded roles: `admin`, `project_manager`, `translator`, `accountant`.

### languages
| Column | Type | Notes |
|---|---|---|
| code | varchar(10) | unique, ISO 639-1 (+ variants), e.g. `ar`, `en`, `fr` |
| name_ar / name_en | varchar(80) | |
| is_rtl | boolean | |
| is_active | boolean | |

### translator_language_pairs
Controls **which projects appear in a translator's portal**.

| Column | Type | Notes |
|---|---|---|
| user_id | FK users | |
| source_language_id | FK languages | |
| target_language_id | FK languages | |

Unique: `(user_id, source_language_id, target_language_id)`.

### clients
| Column | Type | Notes |
|---|---|---|
| name | varchar(190) | |
| type | varchar(20) | `individual` / `company` |
| phone / email | varchar | nullable; `email` is folded to lowercase on write |
| notes | text | nullable — **internal**, never served to the client |
| password | varchar | nullable — set means the client has a website account (M15) |
| status | varchar(20) | `active` / `suspended` — gates the client's own sign-in |
| last_login_at | timestamptz | nullable |
| self_registered | boolean | signed up on the site vs. opened by the office |
| created_by | FK users | **nullable** — a self-registered client has no staff creator |
| deleted_at | timestamptz | soft delete |

Partial unique index `clients_account_email_unique` on `lower(email)` where
`password IS NOT NULL AND deleted_at IS NULL`. Scoped to accounts deliberately: the
office keeps walk-in rows that legitimately share or omit an address, and a blanket
unique index would both fail on existing data and block editing those rows. It is
what makes the login lookup unambiguous.

### projects — central entity
| Column | Type | Notes |
|---|---|---|
| code | varchar(20) | unique, generated `BM-YYYY-NNNNN` |
| client_id | FK clients | nullable (internal jobs) |
| title | varchar(255) | |
| source_language_id / target_language_id | FK languages | |
| country_code | varchar(2) | ISO 3166-1, document origin country |
| service_type | varchar(30) | `certified` / `regular` — extensible |
| priority | varchar(20) | `normal` / `urgent` / `critical` |
| status | varchar(30) | see [02-state-machine.md](02-state-machine.md) |
| declared_pages | int | PM's initial estimate, nullable |
| total_words / total_pages | int | aggregated from source files after counting |
| delivered_words / delivered_pages / delivered_chars | int, null | the translator's newest delivery round (2026-09-05); reports, the project screens and invoices read `COALESCE(delivered, total)`. Pages are the delivered files' own counts — the certified final PDF's count stays on its file row and stopped feeding this on 2026-10-01, when the office found it disagreeing with the translator's files (the letterhead band repaginates) |
| deadline_at | timestamptz | |
| instructions | text | nullable, special instructions |
| quoted_amount | decimal(12,2) | nullable; currency `EGP` default |
| letterhead_id | FK letterhead_templates | nullable until approval |
| created_by | FK users | the PM |
| published_at / completed_at / cancelled_at | timestamptz | nullable milestones |
| cancel_reason | text | nullable |
| deleted_at | timestamptz | soft delete — PM or admin (`projects.manage`), and only while no assignment exists: a claimed project carries a translator's time and delivery, so it is cancelled rather than deleted |

Indexes: `status`, `(status, priority, deadline_at)` (portal query), `deadline_at`, `client_id`, `created_by`,
`(source_language_id, target_language_id, status)` (portal language filter).

### project_stamps — the seals a final carries (2026-09-19)
Replaced `projects.stamp_id`. Some documents go out under more than one seal — the
office's and the sworn translator's, or a small seal on every page and the full one on
the last — so approval picks any number, including none.

| Column | Type | Notes |
|---|---|---|
| project_id | FK projects | `cascade` on delete |
| stamp_id | FK letterhead_templates | `restrict` on delete — a seal a project was certified with cannot be deleted |
| draw_order | smallint | Order picked at approval; later seals are drawn over earlier ones |

Primary key `(project_id, stamp_id)`; index on `stamp_id`.

### project_files
| Column | Type | Notes |
|---|---|---|
| project_id | FK projects | |
| category | varchar(20) | `source` (work file) / `reference` (passport, supporting docs) / `deliverable` (translator upload) / `final` (letterhead-merged output) |
| parent_file_id | FK project_files, null | Supporting documents only: the work file this one is attached to. `cascade` on delete — an ID card has no meaning without its certificate. |
| document_request_id | FK document_requests, null | Set when the file answers a request; also what makes a `reference` file visible to the client. |
| superseded_at | timestamptz, null | The office rejected this round — the wrong ID, a blurry scan. Still on the record, no longer the answer, and **never in the translator's file list** (`ProjectFile::current()`). |
| uploaded_by | FK users, null | Null when the client uploaded it — clients live in `clients`, behind their own guard. |
| uploaded_by_client_id | FK clients, null | The other half of the pair. Exactly one of the two is set. |
| original_name | varchar(255) | |
| disk_path | varchar(500) | S3 key; downloads only via signed temporary URLs |
| mime_type | varchar(120) | |
| size_bytes | bigint | |
| word_count / page_count | int | nullable |
| count_status | varchar(20) | `pending` / `processing` / `done` / `failed` / `not_applicable` |
| count_source | varchar(10) | `auto` / `manual` — manual fallback for scanned docs (OCR is Phase 2) |
| version | int | default 1; re-uploads increment |
| stamp_placements | jsonb, null | Deliverables only: where each seal sits on this document, keyed by stamp id — `{"6": {"anchor": "top-left", "offset_x_mm": 54.5, "offset_y_mm": 138.5, "pages": "last"}}`. Only what was dragged is stored; the merge fills the rest from that seal's template. A seal with no entry sits at its template's position. |
| certification | jsonb, null | Deliverables only (2026-11-14): what this document carries — `{"letterhead_id": 3, "letterhead_pages": "1-3,5", "stamp_ids": [6, 9]}`; `letterhead_id` null = no letterhead (a source), `stamp_ids` [] = no seal. Optional `font` + `font_size_delta` (2026-12-16): one font for the whole .docx and points added to every size, chosen in the preview; absent = the file's own look (`App\Support\DocxTypography`; uploaded fonts are in `document_fonts`). Set by the translator at delivery, replaced at approval. Null = the project's letterhead and seals (files from before this column). See `App\Support\FileCertification`. |

Index: `(project_id, category)`.

### project_notes — the PM's notes to the translator holding the file (2026-12-12)
| Column | Type | Notes |
|---|---|---|
| project_id | FK projects, cascade | |
| assignment_id | FK assignments, null | The assignment it was sent to — who was holding the file. |
| author_id | FK users, null | The PM who wrote it. |
| body | text | Up to 2,000 characters. |
| read_at | timestamptz, null | First time the translator had it on screen (`GET /portal/current`). |

Asked 2026-11-25: «لو حابب يبعت ملحوظة جديدة للمترجم بعد استلام الملف». Only while the
file is held (`claimed`, `revision_requested`); notifies the translator (`project_note`).

### document_requests — "this file needs an ID attached" (2026-09-09)
The office discovers, after the file is already in the system, that a document
cannot be translated correctly without a second one beside it — most often the
holder's ID, for the official spelling of a name.

| Column | Type | Notes |
|---|---|---|
| project_id | FK projects | |
| project_file_id | FK project_files, null | The source file it is about; null = the job as a whole. `nullOnDelete` so deleting a draft's file does not take the correspondence with it. |
| kind | varchar(20) | `identity` / `supporting` |
| status | varchar(20) | `pending` / `fulfilled` / `cancelled` |
| note | text, null | Shown to the client verbatim |
| requested_by | FK users | The PM — or, when `raised_by_translator`, the translator. |
| addressed_to_user_id | FK users, null | Who has to answer. Null = the client (every row before 2026-10-11). A translator's ask about a file staff uploaded names that uploader. `nullOnDelete`. |
| raised_by_translator | boolean, default false | Asked from the portal (2026-10-11). The answer notifies the translator, not the office's "client answered" notice, which names the client. |
| fulfilled_at / cancelled_at | timestamptz, null | |

Index: `(project_id, status)` — the board's "waiting on the client" badge is an
`EXISTS` on exactly this.

What answers a request is one or more ordinary `project_files` rows under
`reference`, carrying `document_request_id` (plural on purpose: a national ID is
two sides). Either side can upload them — the client from their own area, or the
PM on their behalf when the scan arrives by WhatsApp, which is still how most of
them arrive.

**The wrong document is the normal case, not the edge case.** A request is
therefore re-openable rather than answered-once:

- *The office rejects it* — `DocumentRequest::reopen($note)` stamps the current
  attachments `superseded_at`, puts the row back to `pending` with the reason, and
  mails the client. Superseded, not deleted: what a client handed in is part of the
  record of the job, and the row keeps its bytes.
- *The client withdraws it* — they may delete a file **they** uploaded that is not
  yet superseded, on a project that is not settled. `reopenIfUnanswered()` then
  flips the request back to `pending`, which is what puts their upload box back.
- *Either side deletes it outright* — `project_files.destroy` is draft-only for
  everything except a request attachment, because those arrive after publication by
  definition; without the exception a stranger's passport scan could never be
  removed from a live project.

**Files the client sends unasked (2026-09-13).** A client may also upload to their
own live project with no request at all: `reference`, `uploaded_by_client_id` set,
`document_request_id` and `parent_file_id` both null, never counted. They are visible
to the client (`isVisibleToClient()` accepts a `reference` file that either answers a
request or is a client upload), reach the translator like any supporting document,
and follow the same deletion rules as a request attachment — the client removes their
own until the project settles, and the office can remove them from a live project.

**Deliberately not a project status.** The state machine already carries ten, and
every one of them is a transition the PM, the portal and the claim lock all reason
about. "Waiting on the client" is a fact about a file, and it is derived — see
*Derived data* below.

### assignments — the claim record
| Column | Type | Notes |
|---|---|---|
| project_id | FK projects | |
| translator_id | FK users | |
| status | varchar(20) | `active` / `delivered` / `withdrawn` |
| claimed_at | timestamptz | set on claim — time tracking starts |
| delivered_at | timestamptz | set on delivery — time tracking ends |
| work_seconds | int | computed & stored at delivery |
| withdrawn_at | timestamptz | nullable |
| withdrawn_by | FK users | nullable — PM/admin who withdrew |
| withdraw_reason | text | nullable, required by UI on withdraw |

**Critical DB-level guarantees (partial unique indexes):**

```sql
-- A translator can hold at most ONE active assignment (rule: no new file until delivery)
CREATE UNIQUE INDEX one_active_per_translator
  ON assignments (translator_id) WHERE status = 'active';

-- A project can have at most ONE active assignment (rule: exclusive claim)
CREATE UNIQUE INDEX one_active_per_project
  ON assignments (project_id) WHERE status = 'active';
```

Even if application code regresses, double-claiming is **impossible** at the database level.

### daily_word_logs — the translator's own account of a day
| Column | Type | Notes |
|---|---|---|
| user_id | FK users cascade | |
| work_date | date | |
| declared_words | int | what the translator says they produced that day |
| note | text | nullable — e.g. "ملف عقود صعب" |

Unique: `(user_id, work_date)` — re-submitting a day overwrites it. Index on `work_date`.

Deliberately **not** the same number the system computes. The system knows words per
*delivery*, so a file claimed Monday and delivered Thursday lands entirely on Thursday;
this table is the smoother, self-reported view. Reports show the two side by side and
the variance between them — that gap is the feature, not a bug to reconcile away.

Self-reported figures that managers read, so every edit is written to `activity_log`
under the `daily-words` log name.

### status_transitions — lifecycle history
| Column | Type | Notes |
|---|---|---|
| project_id | FK projects | |
| from_status / to_status | varchar(30) | |
| actor_id | FK users | nullable (system transitions e.g. merge job) |
| note | text | nullable (withdraw reason, rejection note…) |
| created_at | timestamptz | no updated_at — immutable |

### letterhead_templates
| Column | Type | Notes |
|---|---|---|
| name | varchar(150) | |
| kind | varchar(20) | `letterhead` (full-page PDF/DOCX background) / `stamp` (PNG with transparency) |
| disk_path | varchar(500) | |
| preview_path | varchar(500) | rendered thumbnail for picker UI |
| placement | jsonb | stamp positioning: page(s), x/y anchor, scale |
| is_active | boolean | |
| created_by | FK users | |

### report_exports — async report generation
| Column | Type | Notes |
|---|---|---|
| user_id | FK users | requester |
| report_type | varchar(50) | `translator_performance`, `pm_performance`, `monthly_summary`, `projects_registry` |
| params | jsonb | filters (date range, user, language, status…) |
| format | varchar(10) | `xlsx` / `pdf` |
| status | varchar(20) | `queued` / `processing` / `done` / `failed` |
| disk_path | varchar(500) | nullable until done |

### quote_requests — public-site enquiries (M13, soft-deleted)
| Column | Type | Notes |
|---|---|---|
| reference | varchar(20) UK | `RQ-4KX7-9M2D` — **random, never sequential**; it is the visitor's only credential, so a countable code would expose everyone else's quote |
| name / email / phone / organization | varchar | the requester; no user account is ever created |
| title, source_language_id, target_language_id | | languages nullable — visitors often don't know, the manager fills them in at conversion |
| service_type, priority, declared_pages, needed_by, details | | as submitted |
| status | varchar(30) | `new` → `reviewing` → `quoted` → `accepted` → `converted`, plus `declined`. Own lane; **not** the project state machine |
| quoted_amount, currency, turnaround_days, response_note | | our answer |
| responded_at, responded_by | | null until sent — the public resource gates the figures on this, so a half-typed price never leaks |
| client_id, project_id | FK, nullable | set at conversion; `project_id` non-null means terminal |
| ip_address, user_agent | varchar | light abuse trace for an endpoint anyone can POST to |

Indexes: `status`, `email`, `(status, priority, created_at)` for triage ordering.

### quote_request_files — visitor uploads (M13)
| Column | Type | Notes |
|---|---|---|
| quote_request_id | FK cascade | |
| original_name, disk_path, mime_type, size_bytes | | |

Separate from `project_files` deliberately: untrusted uploads with no uploader account,
no word counting and no category. Conversion **copies** them into the project (originals
stay put, so the priced evidence survives later revisions).

### Supporting tables
- **notifications** — standard Laravel notifications table (in-app), mail sent in parallel via queue.
- **activity_log** — spatie/laravel-activitylog; records every create/update/state-change with causer. Admin-read-only UI. No update/delete endpoints — immutable by construction.
- **settings** — key/jsonb value: due-soon threshold (default 24h), working hours, notification toggles, `company_id` ready for multi-tenancy.

## Concurrency strategy

The claim operation (the heart of the system):

```sql
BEGIN;
  -- lock the project row; second concurrent claimer blocks here
  SELECT id, status FROM projects WHERE id = :id FOR UPDATE;
  -- verify still 'available' (loser of the race sees 'claimed' and aborts with 409)
  INSERT INTO assignments (project_id, translator_id, status, claimed_at)
    VALUES (:id, :translator, 'active', now());  -- partial unique indexes enforce both rules
  UPDATE projects SET status = 'claimed' WHERE id = :id;
COMMIT;
```

Then broadcast `ProjectClaimed` on Reverb → the project disappears from all other translators' portals in real time.
UI failure path: loser gets a friendly "تم استلام الملف من مترجم آخر" toast and the list refreshes.

## Derived data (never stored as status)

- **Late** (`متأخر`): `deadline_at < now()` AND status not in (`completed`, `cancelled`, `archived`).
- **Due soon**: `deadline_at` within threshold (setting, default 24h) AND not delivered.
- **Awaiting a client document** (`بانتظار مستند من العميل`): any `document_requests`
  row on the project still `pending`. `Project::awaitsDocuments()` answers it from
  the loaded relation on the detail page and from a `withExists` alias on the list,
  so neither view pays for the other's shape.
- Both are computed in queries/scopes and flagged by a scheduled command (every 5 min) for notifications — a project must never be "stuck" in a `late` status after delivery.
