# 03 — Modules & API Contract

Modules map 1:1 to the client's priced contract items (total 85,000 EGP), so scope tracking = billing tracking.

| # | Module | Contract item (Arabic) | EGP | Sprint |
|---|---|---|---|---|
| M1 | Infrastructure & database | البنية الأساسية وقاعدة البيانات | 6,000 | S1 |
| M2 | Users, roles & permissions | المستخدمون والأدوار والصلاحيات | 8,000 | S1 |
| M3 | Project management | وحدة إدارة المشاريع | 12,000 | S2 |
| M4 | Translator portal | بورتال المترجم | 14,000 | S3 |
| M5 | Time tracking & project states | تتبع وقت العمل وحالات المشاريع | 7,000 | S2–S3 |
| M6 | Statistics dashboard | لوحة الإحصائيات | 9,000 | S4 |
| M7 | Comprehensive reports & exports | إدارة المشاريع الشاملة والتقارير | 5,000 | S4 |
| M8 | Activity log | سجل النشاطات | 3,000 | S2 (infra) / S4 (UI) |
| M9 | Letterhead & stamps | الـ Letterhead والأختام | 11,000 | S4 (spike in S1) |
| M10 | Notifications | نظام الإشعارات | 5,000 | S3 |
| M11 | QA & testing | الاختبار وضمان الجودة | included | all |
| M12 | Deployment, training & docs | النشر والتدريب والتوثيق | 5,000 | S1 + S4 |

**Outside the 85,000** — built on request, priced separately:

| # | Module | Contract item (Arabic) | EGP | Sprint |
|---|---|---|---|---|
| M13 | Public website & quote requests | الموقع العام وطلبات التسعير | change request | post-S4 |
| M14 | Invoices — client billing | الفواتير | change request (agreed 2026-09-05) | post-S4 |
| M15 | Client accounts & client area | حسابات العملاء ومنطقة العميل | change request (2026-09-07) | post-S4 |

> M13 is **not** one of the twelve priced items. It is the "client-facing portal"
> change request from `HANDOFF.md` §7b, and it carries the manual half of the
> quotation engine (a manager types the price; there is still no rate card). Keep it
> in its own line on any invoice — the twelve modules above are already sold.

> **M14** is the "invoicing & payments" change request from the same list, agreed
> with the client on 2026-09-05, in its minimal shape: pick the client, the system
> sums the **delivered** page counts of finished un-invoiced projects (the
> translator's newest delivery round, not the certified PDF — 2026-10-01), type a
> per-page rate or a lump sum, and a numbered PDF invoice (`INV-YYYY-NNNNN`) comes
> out and is stored. Line items are a snapshot; `projects.invoice_id` guards double
> billing. Permissions: `invoices.view` / `invoices.manage` (PM, accountant, admin).
> Payments, VAT, voiding and ETA e-invoicing are explicitly NOT included.
> **Editable since 2026-09-07** (`PUT /invoices/{id}`): the office asked to correct
> an invoice rather than re-issue it. The number, the issue date and the client are
> fixed — those are the invoice's identity, and re-issuing to fix a mistyped rate
> would burn a number and leave a gap in the sequence. Everything else (billed set,
> rate or lump sum, currency, notes) is rebuilt from scratch and the stored PDF is
> re-rendered over the same path, so a link already handed out keeps working and can
> never disagree with the row. Dropped projects are released back to billable in the
> same transaction that claims added ones; `total_pages` and `unit_price` joined the
> activity log so a correction leaves a trail.

> **M15** turns the M13 website from a brochure with a tracking box into a place a
> client signs in. It is the second half of the same "client-facing portal" change
> request and is not covered by the twelve priced modules — bill it on its own line
> beside M13 and M14. What it adds: a client account (a password on the existing
> `clients` row), sign-in and self-registration on the website, the client's own
> area (profile, project history, page counts, certified-file downloads, invoices),
> and on the office side a password field on the client form plus a full client file
> page. Password **reset by email** is deliberately not in it: production SMTP is
> still `smtp.example.com`, so no mail this system sends arrives. Until that is
> fixed the office resets a client's password from the admin screen, and a returning
> client whose email the office already holds is told to contact the office rather
> than being allowed to claim that row unverified.

## API conventions

- Base: `/api/v1` · Auth: Sanctum bearer tokens · JSON only.
- **Authorization:** every endpoint behind policy checks; translators can only ever read/write their own assignments.
- **PM project scope (docs/00 "own/all projects, configurable" — built 2026-09-19):** a PM
  sees and acts on the projects they own (`projects.created_by`) plus unowned client
  submissions; any other `/projects/{project}` route answers 403 (`project.visible`
  middleware). The list, the search, the dashboard, the client file and the invoice
  dialog are narrowed the same way (`Project::visibleTo()`). `projects.view-all` lifts
  it: admin and accountant hold it, and granting it to `project_manager` switches the
  office back to "every PM sees everything". Reports are not narrowed. The admin's list
  shows each project's PM and translator and filters by them — `created_by` (a user id,
  or `none` for an untaken client submission) and `translator_id` (withdrawn translators
  excluded); `GET /projects/filter-options` lists the people, for `projects.view-all` only.
- **Pagination:** cursor-based for portals/feeds, page-based for admin tables (`per_page` ≤ 100).
- **Filtering:** query params (`status`, `priority`, `client_id`, `lang_pair`, `date_from/to`, `late=1`, `q` for search).
- **Errors:** RFC-style envelope `{ "message", "errors": {field: []}, "code" }`; 409 for claim races, 422 for forbidden transitions.
- **Files:** direct-to-S3 multipart upload via presigned URLs; downloads via short-lived signed URLs only.
- **Localization:** `Accept-Language: ar|en` switches validation/notification strings.
- **Rate limits:** auth 5/min; claim endpoint 10/min per user; default 60/min.

## Endpoints by module

### M2 — Auth, users & roles
```
POST   /auth/login · POST /auth/logout · GET /auth/me · PUT /auth/me/password
GET|POST /users · GET|PUT|DELETE /users/{id}
PUT    /users/{id}/status            (activate / suspend — immediate token revoke)
GET|PUT /users/{id}/language-pairs   (translator portal visibility)
GET    /roles · GET /permissions · PUT /roles/{id}/permissions
```

### M3 — Clients & projects (PM)
```
GET|POST /clients · GET|PUT|DELETE /clients/{id}
GET|POST /projects · GET|PUT /projects/{id}
DELETE /projects/{id}                (soft delete; refused once any translator has
                                      claimed it — cancel those instead. A converted
                                      quote request goes back to `accepted`)
POST   /projects/{id}/publish        (draft → available)
POST   /projects/{id}/cancel         (reason required)
POST   /projects/{id}/withdraw       (claimed → available, reason required)
POST   /projects/{id}/files          (presigned upload init: category source|reference;
                                      a reference upload may carry parent_file_id
                                      and/or document_request_id — see M16)
DELETE /projects/{id}/files/{fileId} (draft only)
PUT    /projects/{id}/files/{fileId}/manual-count   (scanned-doc fallback)
GET    /projects/{id}/timeline       (status_transitions history)
GET    /projects/{id}/notes          (the PM's notes to the translator, newest first, with
                                      read_at — 2026-12-12)
POST   /projects/{id}/notes          (projects.manage; {body} — only while claimed or
                                      revision_requested, else 422; notifies the
                                      translator; they are listed in /portal/current
                                      `notes` and marked read there)
GET    /languages · GET /countries
```

### M4 — Translator portal
```
GET    /portal/queue                 (available projects for my language pairs,
                                      ordered: priority DESC, deadline ASC — server-enforced)
POST   /portal/claim/{projectId}     (atomic; 409 on race/active-file conflict)
GET    /portal/current               (my active assignment + files + instructions)
POST   /portal/deliver               (attach deliverable file, claimed → delivered. Optional
                                      certification[i] / stamp_placements[i], JSON per
                                      file — the translator's per-file choice, see M9)
GET    /portal/deliveries            (my deliveries still `delivered` — not yet opened
                                      by the PM — with the newest round's files)
POST   /portal/deliveries/{projectId}/files          (add files[] to that round, or
                                      swap one: `replaces` = file id, exactly one file)
DELETE /portal/deliveries/{projectId}/files/{fileId} (refused for the last file)
GET    /portal/history               (my delivered work, read-only, with work durations)
```

**Realtime (Reverb websockets, replaces portal/bell polling):**
```
POST /broadcasting/auth              (Sanctum bearer + active middleware)

private-portal.{srcLangId}.{tgtLangId}   requires portal.access + owning the pair
  .project.published | .project.claimed | .project.withdrawn | .project.cancelled
  payload: portal-safe project summary (never client identity or pricing)

private-App.Models.User.{id}             owner only
  .project.delivered                     (to the project creator — data freshness)
  Laravel broadcast notifications        (all in-app notifications → live bell/toasts)
```

### M5 — Review & finalization (PM)
```
POST   /projects/{id}/review/open        (delivered → in_review)
POST   /projects/{id}/review/request-revision   (note required)
POST   /projects/{id}/review/approve     (certification: {file_id: {letterhead_id|null,
                                          letterhead_pages, stamp_ids[]}} — per file, must
                                          cover every file of the round (422 otherwise);
                                          stamp_placements: {file_id: {stamp_id:
                                          position|null} | null}. Older dialogs send
                                          letterhead_id + stamp_ids[] for the whole
                                          project instead — still accepted, and it clears
                                          any per-file choice. A single stamp_id too)
GET    /projects/{id}/files/{fileId}/stamp-surface   (letterhead_id | without_letterhead,
                                          letterhead_pages, page)
POST   /projects/{id}/files/{fileId}/preview         (multipart: certification, stamp_placements
                                          as JSON → that file rendered as approval would
                                          certify it, no watermark; nothing is saved)
POST   /projects/{id}/merge/retry        (after merge failure)
GET    /projects/{id}/final-file         (signed download URL)
```

### M6 — Dashboard
```
GET /dashboard/summary       (counts by status, late count, words/pages totals — cached 60s)
GET /dashboard/throughput    (completed per day/week, words per week — charts)
GET /dashboard/workload      (per-translator: current file, load, late flags)
GET /dashboard/late          (late & due-soon projects with reasons/ages)
```

### M7 — Reports (async exports)
```
GET  /reports/translators    (files, pages, words, hours per translator; date range)
GET  /reports/productivity   (delivered vs declared words, monthly target, achieved %; date range)
GET  /reports/daily_words    (day-by-day detail behind the above; optional translator_id)
GET  /reports/pms            (projects managed, on-time %, revision rates)
GET  /reports/monthly        (company summary)
GET  /reports/projects       (filterable registry)
POST /reports/export         ({report_type, params, format: xlsx|pdf} → report_exports job)
GET  /reports/exports        (my exports + status + signed download URLs)
```

`productivity` and `daily_words` exist because docs/00 defines the accountant as
reading productivity reports **for payroll** — they hand over the figures, and the
incentive arithmetic stays in the accountant's own spreadsheet. **No rate, salary,
tier, bonus or deduction is computed anywhere in this system**; a payroll engine is
a separate paid module (see docs/HANDOFF.md §7b and §10).

Two columns, never one: `delivered_words` is the system's own count, credited on the
delivery date; `declared_words` is what the translator recorded for that day. The gap
between them is expected — a file claimed Monday and delivered Thursday puts every
word on Thursday — and both screens say so on the page.

### M4b — The translator's own daily word log
```
GET  /portal/daily-words     (portal.access; ?month=YYYY-MM, defaults to the current month.
                              Own rows only; the current month stops at today)
POST /portal/daily-words     (portal.access; {work_date, declared_words, note} — upsert per day.
                              Rejects the future, back-dating past 45 days, and >20,000 words.
                              Every edit is activity-logged under `daily-words`)
```

### M8 — Activity log (admin only)
```
GET /activity-log            (filter: user, project, action type, date range; read-only — no mutations exist)
```

### M9 — Letterheads & stamps (admin)
```
GET  /letterheads                (letterheads.view; filters: kind, active)
GET  /letterheads/{id}/asset     (letterheads.view; inline stream for previews)
POST /letterheads                (letterheads.manage; multipart: name, kind, asset PNG|JPG|PDF ≤10MB,
                                  is_active, placement JSON)
PUT|DELETE /letterheads/{id}     (letterheads.manage; asset replacement uses POST + _method=PUT,
                                  delete blocked while a project references the template)
POST /letterheads/{id}/preview   (letterheads.manage; renders the template over a
                                  two-page Arabic specimen and returns the PDF inline)
```

`placement` (normalized on write by `App\Support\PlacementConfig`, physical page geometry in mm):
```
pages: all|first|last · anchor: {top|middle|bottom}-{left|center|right}
offset_x_mm · offset_y_mm · width_mm (null = full page width) · opacity · layer: background|foreground
```

Letterheads carry two extra keys describing the band their own artwork occupies:
```
content_top_mm · content_bottom_mm     (default 0 = overlay only, no reflow)
```
When either is set, `MergeFinalFileJob` scales each deliverable page down to fit
between them, so translated text can never land on the header/footer artwork.
`PlacementConfig::resolveContentRect()` computes it; `web/src/lib/placement.ts`
(`contentBandStyle`) mirrors it for the admin preview — **change both together**.

Stamp assets are trimmed to their ink bounding box on upload
(`App\Support\ImageTrimmer`): offices scan a stamp on a full sheet, and without the
trim `width_mm` would size the *paper* rather than the stamp.

**Several seals on one document (2026-09-19).** Approval takes `stamp_ids[]`, stored in
`project_stamps` and drawn in that order. Positions are per file *and* per seal
(`project_files.stamp_placements`, keyed by stamp id), because two seals on one page
cannot share a spot. The translator can place every active seal at delivery; the PM
chooses which seals the file actually carries and can move any of them. While one seal
is being dragged, the document's others show faintly where they will land
(`sealRectMm()` in `web/src/lib/placement.ts` mirrors `PlacementConfig::resolveRect()`
— **change both together**). A screen loaded before this change sends a single
`stamp_id` and a flat position; both are still accepted and keyed to that seal
(`PlacementConfig::sanitizeStampMap()`).

**Per-file certification (2026-11-14).** A round is a source and a target, and the
office certifies them differently — the source with its seal alone, no letterhead; the
target with letterhead + seal, or the letterhead alone — each on its own pages. So the
choice is made per file, in one window both roles use
(`web/src/components/letterheads/file-certification.tsx`): pick a file, choose
letterhead / seal / both / none and the pages, place each seal, move to the next file.
The translator's choice is stored at delivery and the PM's dialog opens on it.

- `font` / `font_size_delta` (optional, .docx only, 2026-12-16): chosen in the preview,
  stored in `certification`, also accepted by both `preview` and `stamp-surface`
  endpoints; a non-.docx file gets 422
- **Office fonts** (2026-12-16): `GET|POST /fonts`, `DELETE /fonts/{id}`
  (`letterheads.manage`) and `GET /document-fonts` (names the preview offers, any staff
  user). Files live on the `fonts` disk = the `office-fonts` volume Gotenberg mounts.
  `ActivateDocumentFontsJob` converts a probe page until it is drawn in the font, then
  marks it `ready`; no converter restart is needed. `replaces_installed` = the name was
  already in the list (Calibri), so the upload adds no new one
- `project_files.certification` = `{letterhead_id, letterhead_pages, stamp_ids}`
  (`App\Support\FileCertification`). Each seal's pages stay in `stamp_placements`.
  Null = the project's letterhead and seals — every file delivered before this.
- **Pages** are a preset (`all|first|last`) or a page list — `"1-3,5"`, stored in that
  one spelling; Arabic-Indic digits and the Arabic comma are accepted
  (`PlacementConfig::pages()`, mirrored by `pageList()`/`canonicalPages()` in
  `web/src/lib/placement.ts` — **change both together**). The list is in the final
  PDF's page numbers.
- At approval the project's `letterhead_id` / `project_stamps` are derived from the
  files (first letterhead used, every seal used) — the project page reads them and
  they stop a template in use from being deleted.
- Each file still becomes its own final; source and target are not combined into one
  PDF.
- **«معاينة»** in the same window renders the chosen file: the PM's through
  `POST /projects/{id}/files/{fileId}/preview` (clean), the translator's through
  `/portal/preview` (watermarked «مسودة — غير معتمدة» — the certified file only exists
  after approval). The portal's «معاينة بالترويسة والختم» opens this same window; the
  separate draft-preview dialog is gone.

### M10 — Notifications
```
GET  /notifications · PUT /notifications/read (ids[]) · PUT /notifications/read-all
GET|PUT /notification-preferences     (personal — no permission gate)
```

Preferences switch the **mail channel only**; `database` (the bell, system of record) and
`broadcast` (live toast) are always on. Families are registered in
`App\Support\NotificationPreferences` — `project_available`, `project_delivered`,
`revision_requested`, `project_withdrawn`, `deadline_alerts`, `report_ready`,
`merge_status` (M9b: final file ready / merge failed), `quote_received` (M13: a new
website quote request) — all defaulting to mail-on. A missing row means "default", so `PUT` takes a partial map:
```
PUT  { "preferences": { "deadline_alerts": false } }
GET  { "data": {family: bool, …}, "families": [{key, label, description}, …] }
```
Every `via()` builds its channel list through `RespectsMailPreference::channelsFor()`;
new notification classes must do the same or they silently bypass the opt-out.

### M13 — Public website & quote requests

The only unauthenticated surface in the system. Everything here is reachable by
anyone on the internet, so each route is rate-limited and each response is
deliberately narrower than its staff-side twin.

```
GET  /public/languages                    (the form's language catalogue)
GET  /public/quote-requests/limits        (max files / size / extensions — the UI reads
                                           its own limits so it can't drift from validation)
POST /public/quote-requests               (throttle:quote-submissions — 5/hour per IP;
                                           multipart, up to 10 files × 25 MB, document
                                           formats only; returns the tracking reference)
GET  /public/quote-requests/{reference}   (throttle:quote-lookups — 20/min per IP)
```

Staff side:
```
                                          -- quotes.view --
GET  /quote-requests                      (filters: q, status, priority, open=1; server-side sort)
GET  /quote-requests/{id}
GET  /quote-requests/{id}/files/{fileId}  (attachment download)

                                          -- quotes.manage --
PUT  /quote-requests/{id}/status          (new|reviewing|accepted|declined — accepted
                                           requires a sent quote; converted is terminal)
POST /quote-requests/{id}/respond         (quoted_amount, currency, turnaround_days,
                                           response_note, notify_client — mails the requester)
DELETE /quote-requests/{id}               (soft delete; blocked once converted)

                                          -- quotes.convert --
POST /quote-requests/{id}/convert         (creates a draft Project + optional Client,
                                           copies attachments in as source files)
```

**Why answering and converting are separate permissions.** Pricing an enquiry is
accounting work, so the **accountant holds `quotes.manage`** and replies to the client
themselves — they are also notified when a request arrives (the notification targets
`quotes.manage`, not `quotes.view`). Converting is not accounting: it opens a project and
puts work in front of translators, so `quotes.convert` stays with the PM and admin. An
accepted request the viewer cannot convert shows a hand-off banner rather than looking
stuck. Same three-way shape as `projects.view|manage|review`.

**Status lane** — separate from the project state machine on purpose; nothing here is
claimable, countable or assignable:
```
new → reviewing → quoted → accepted → converted
                     ↓         ↓
                  declined ←───┘        (declined is reopenable; converted is not)
```

**The reference is the credential.** `RQ-4KX7-9M2D` is eight characters from a
31-symbol alphabet (~40 bits) with the confusable glyphs — `0/O`, `1/I/L` — removed,
generated by `App\Services\QuoteReferenceGenerator`. Anyone holding it sees the quote,
which is the point: visitors have no account. Two rules follow, and both are load-bearing:

- References are **random, never sequential**. A sequential code would let one visitor
  count up to everyone else's quote.
- `PublicQuoteRequestResource` shows quote figures only once `responded_at` is set, so a
  price a manager is still typing never leaks to a client refreshing the page.

**Rate limiters must stay named.** `RateLimiter::for('quote-submissions'|'quote-lookups')`
is registered in `AppServiceProvider`. An inline `throttle:5,60` would key off domain+IP
and *not* the path — one bucket shared with every other unauthenticated throttled route,
so five quote submissions would lock the same visitor out of `/auth/login` for an hour.
`QuoteRequestTest::test_exhausting_the_public_submission_limit_does_not_lock_the_login_endpoint`
pins this down; it fails the moment someone inlines the throttle again.

**Conversion copies, never moves.** `QuoteRequestController::copyAttachments()` duplicates
the visitor's uploads into `projects/{id}/source/`. The originals stay under
`quote-requests/{id}/` so the request remains auditable evidence of what was actually
priced, even after the project's own files are revised.


### M15 — Client accounts & the client area

A **second guard on a second table**, not a role on `users`. `config/auth.php`
declares `client` (provider `clients`) and — critically — pins `sanctum` to the
`users` provider: Sanctum registers `auth.guards.sanctum` with `provider => null`
when the app leaves it undefined, and a null provider makes its guard accept *any*
tokenable. Once clients hold Sanctum tokens, that null would let a client's token
authenticate against `auth:sanctum` and reach every staff route not behind a
permission gate. `ClientPortalTest` pins both directions of the crossover.

```
                                          -- public --
POST /client/auth/register                (throttle:5/min — self-registration)
POST /client/auth/login                   (throttle:5/min)

                                          -- auth:client + active --
POST /client/auth/logout · GET /client/auth/me
PUT  /client/auth/me                      (own name / type / phone; NOT the email)
PUT  /client/auth/me/password             (revokes every other session)
GET  /client/overview                     (profile + history in numbers + recent projects)
GET  /client/projects                     (filter: stage; drafts never appear)
GET  /client/projects/{id}
GET  /client/projects/{id}/files/{fileId}/download   (source + final only)
GET  /client/projects/{id}/final-files    (all certified files as one zip)
GET  /client/invoices · GET /client/invoices/{id}/download
```

Office side (`clients.view` / `clients.manage`):
```
GET    /clients/{id}/overview             (the client file: stats, projects, invoices, quotes)
POST   /clients · PUT /clients/{id}       (now accept `password` + `status`)
DELETE /clients/{id}/account              (revoke the login, keep the client and their history)
```

**What the client is never shown.** Three narrowings, all deliberate:

- **Statuses collapse.** `Project::CLIENT_STAGES` maps the nine internal statuses onto
  four (`in_progress` / `in_review` / `ready` / `completed`, plus `cancelled`). A client
  has no use for "claimed" vs "delivered" vs "approved", and publishing it would expose
  who is working on what and how often a file bounced back for revision.
  `ClientProjectResource` carries no `status` and no `assignment` at all.
- **Drafts stay internal.** A draft is the office still assembling the record — no
  deadline committed, often no files — so it is excluded from every client query.
- **`clients.notes` is office-only.** `ClientAccountResource` exists precisely so the
  client's own profile cannot serve the notes kept *about* them; `ClientResource`, which
  does carry them, is never returned on a `/client/*` route.

**Scope comes from the session, never the request.** No client-area endpoint takes a
client id. Rows belonging to someone else answer **404**, not 403, so ids cannot be
probed. Suspending a client (or resetting their password) deletes their tokens, and
`EnsureUserIsActive` — the same middleware staff run through — cuts off any request that
arrives on an already-issued one.

### M16 — Document requests: "this file needs an ID attached" (2026-09-09)

**Scope note.** A change request, and an extension of the client-portal line
(M13 + M15), not a new module — see `docs/HANDOFF.md` §7b. The PM half is not:
attaching supporting documents to a project is already inside the priced M3
("رفع ملفات داعمة متعددة مرتبطة بالمشروع") and shipped long ago; what M16 adds
there is only the link from an attachment to a *particular* work file, folded in
as a refinement of the same feature. What is billable is the client uploading it
themselves — the first write the client area has ever had.

The loop: the PM asks → the client sees it at the top of their project page and
uploads → the request closes and the file lands on the project, linked to the work
file it belongs to → the translator, who already sees `reference` files on the
project they hold, gets it with no portal change at all.

```
                                          -- projects.manage --
POST   /projects/{id}/document-requests             (project_file_id?, kind, note?)
POST   /projects/{id}/document-requests/{rid}/reopen  (note REQUIRED — ask again)
DELETE /projects/{id}/document-requests/{rid}       (withdraw an ask)
DELETE /projects/{id}/files/{fileId}                (request attachments: now allowed
                                                     after the draft, see below)

                                          -- auth:client --
POST   /client/projects/{id}/files                  (files[]; document_request_id?
                                                     — with it: answer that OPEN request;
                                                     without it: send files unasked, 422
                                                     once the project is settled)
DELETE /client/projects/{id}/files/{fileId}         (withdraw their own upload, asked for
                                                     or not)

                                          -- portal.access (2026-10-11) --
POST   /portal/document-requests                    (project_file_id?, kind, note REQUIRED;
                                                     only on the project they hold)
DELETE /portal/document-requests/{rid}              (withdraw their own open ask)

                                          -- projects.manage --
POST   /projects/{id}/document-requests/{rid}/forward (note? — pass a translator's ask
                                                     addressed to the office on to the client)
```

**The translator asks too (2026-10-11).** From the current-file card in the portal
(«طلب مستند / هوية»). The ask goes to whoever uploaded the file it is about: a file the
client sent from their area → the client (mail + their upload box), with the owning PM
told in-app; a file staff uploaded → that person's bell (or the owning PM if they are
no longer active); no file → the owning PM. One ask per file+kind across everyone, so
an ask the office already made is refused — the portal lists every non-cancelled ask
on the project (addressee shown as client/office, never a name). An ask addressed to
the office never appears in the client's area and cannot be answered from it. Whoever
answers, through either upload path, the translator is notified
(`requested_document_arrived`) while they still hold the project; the notice names
neither the client nor the staff member. Notification family: `document_requested`.

- **A request names a file, not a project.** A visa batch is four certificates for
  four people, and "we need the ID" is unanswerable unless the ask says whose.
- **The client's upload stays on the safe side of the quote.** It began as the
  narrowest write that did the job — only an answer to an OPEN request. On
  2026-09-13 the client asked for the obvious next thing: send a second document
  without waiting to be asked. So `document_request_id` is now optional, and the
  protection moved to where it actually matters: everything still lands as
  `reference`, never `source`. Source files are the quote basis — counted, the first
  names the project, frozen after publication for the office too — and a client
  upload moves none of that. The PM is notified of every batch
  (`DocumentSuppliedNotification` with a null request) and decides what it means for
  the job; a settled project takes nothing more.
- **Mime allowlist**, narrower than the office's own uploader: PDF and photos only.
  This endpoint takes identity papers off the open internet.
- **Visibility.** `ProjectFile::isVisibleToClient()` adds `reference` files that
  answer a request or that the client uploaded to the source+final the client already
  saw. The office's own supporting material (an internal glossary, a previous
  translation) stays internal because it carries neither.
- **Notifications.** The client is mailed the ask (mail only — the preference
  registry is a staff screen), and the PM who asked plus the project's creator get
  the `document_supplied` family when it arrives or is withdrawn. ⚠️ The client mail
  delivers nowhere until production `MAIL_HOST` stops being a placeholder; the
  banner in the client area is the channel that works today.

**The wrong document (2026-09-09, same batch).** The first thing that happened in
the wild: a client uploads the wrong file, and — because the upload closed the
request — neither side could undo it. Three ways out, one concept: *the answer to
a request can be revised*.

- **The office asks again** (`/reopen`, reason required). The reason is not
  bureaucracy: it reaches the client as "the document you sent cannot be used", and
  without it they send the same photo back. The rejected files are marked
  `superseded_at` — kept on the record, dropped from the answer, and **removed from
  the translator's file list and download route**, which is the part that matters:
  a translator cannot tell two ID cards apart and would spell the name off
  whichever came first.
- **The client withdraws their own upload.** Only a file they uploaded, only while
  it is not superseded, only on a live project. Deleting the last one reopens the
  request, which is what makes their upload box reappear — the fix for "I sent the
  wrong photo" without needing the office at all.
- **Either side deletes outright.** `ProjectFileController::destroy` lifts its
  draft-only rule for request attachments alone; work files, deliveries and
  certified output keep it.

`DocumentRequest::reopen()` and `reopenIfUnanswered()` both `refresh()` first, and
that is load-bearing rather than defensive: a caller holding an instance from
before the client's upload still has `status` = `pending` in memory, `forceFill`
would leave the attribute clean, and the save would silently not reopen anything.

## Document-processing pipeline (queue jobs)

| Job | Trigger | Does |
|---|---|---|
| `CountWordsJob` | source file uploaded | DOCX → parse XML (PHPWord); readable PDF → pdftotext; scanned → mark `not_applicable`, prompt manual count |
| `MergeFinalFileJob` | approve transition | deliverable → PDF via Gotenberg (PDFs pass through untouched; a .docx has its page margins widened first so the text reflows inside the content band at full size) → FPDI redraw: letterhead behind, deliverable page inside the content band, the seals on top in the order chosen, each at its own position → store as `final` file → transition to `completed`. On failure the project **stays `approved`** with `merge_error` set and PM+admin notified; `POST /projects/{id}/merge/retry` re-runs it |
| `GenerateReportJob` | export request | build xlsx (Laravel Excel) / PDF, store, notify requester |
| `DeadlineScannerCommand` | scheduler (5 min) | flag due-soon/late, fire one-time notifications per escalation level |
