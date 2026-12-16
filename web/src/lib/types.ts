export type Role = "admin" | "project_manager" | "translator" | "accountant";

export interface Language {
  id: number;
  code: string;
  name_ar: string;
  name_en: string;
  is_rtl: boolean;
}

export interface LanguagePair {
  id: number;
  source_language_id: number;
  target_language_id: number;
  source_language?: Language;
  target_language?: Language;
}

export interface User {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  status: "active" | "suspended";
  locale: string;
  monthly_word_target: number | null;
  last_login_at: string | null;
  created_at: string;
  roles: Role[];
  language_pairs?: LanguagePair[];
}

export interface Paginated<T> {
  data: T[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

export const ROLE_LABELS: Record<Role, string> = {
  admin: "الإدارة",
  project_manager: "مدير مشاريع",
  translator: "مترجم",
  accountant: "محاسب",
};

export interface Client {
  id: number;
  name: string;
  type: "individual" | "company";
  phone: string | null;
  email: string | null;
  notes: string | null;
  /** M15 — whether this client can sign in on the website. */
  has_account: boolean;
  status: "active" | "suspended";
  self_registered: boolean;
  last_login_at: string | null;
  projects_count?: number;
  invoices_count?: number;
  created_at: string;
}

/** The signed-in client's own profile — no internal office fields. */
export interface ClientAccount {
  id: number;
  name: string;
  type: "individual" | "company";
  phone: string | null;
  email: string;
  status: "active" | "suspended";
  last_login_at: string | null;
  member_since: string;
}

/**
 * What a client is told about a project. The internal pipeline (claimed,
 * delivered, in_review, approved …) never leaves the API — see
 * Project::CLIENT_STAGES. `submitted` is a project the client started themselves
 * and the office has not published yet.
 */
export type ClientStage =
  | "submitted"
  | "in_progress"
  | "in_review"
  | "ready"
  | "completed"
  | "cancelled";

export const CLIENT_STAGE_TONES: Record<ClientStage, "green" | "red" | "slate" | "violet" | "amber" | "blue"> = {
  submitted: "slate",
  in_progress: "blue",
  in_review: "amber",
  ready: "violet",
  completed: "green",
  cancelled: "slate",
};

export const CLIENT_STAGE_LABELS: Record<ClientStage, string> = {
  submitted: "بانتظار مراجعة المكتب",
  in_progress: "قيد التنفيذ",
  in_review: "قيد المراجعة",
  ready: "جاهز للاستلام",
  completed: "مكتمل",
  cancelled: "ملغي",
};

export interface ClientProjectFile {
  id: number;
  category: "source" | "reference" | "final";
  /** Set on the supporting documents the client supplied themselves. */
  document_request_id?: number | null;
  /** Sent from the client area — theirs to delete while the project is still open. */
  uploaded_by_client?: boolean;
  original_name: string;
  size_bytes: number;
  page_count: number | null;
  word_count: number | null;
  created_at: string;
}

export interface ClientProject {
  id: number;
  code: string;
  title: string;
  stage: ClientStage;
  stage_label: string;
  stage_hint: string;
  service_type: "certified" | "regular";
  priority: Priority;
  country_code: string | null;
  /** Pages first: the delivered basis once it exists, the source count until then. */
  pages: number | null;
  words: number | null;
  is_delivered_basis: boolean;
  deadline_at: string | null;
  quoted_amount: string | null;
  currency: string | null;
  published_at: string | null;
  completed_at: string | null;
  cancelled_at: string | null;
  created_at: string;
  source_language?: Language;
  target_language?: Language;
  invoice_number?: string | null;
  has_final_file?: boolean;
  /** The office is waiting on a document from this client — their action, not ours. */
  awaiting_documents?: boolean;
  files?: ClientProjectFile[];
  document_requests?: DocumentRequest[];
}

export interface BillingTotal {
  currency: string;
  invoices: number;
  amount: string;
}

export interface ClientOverview {
  client: ClientAccount;
  stats: {
    projects_total: number;
    by_stage: Record<ClientStage, number>;
    total_pages: number;
    total_words: number;
    billing: BillingTotal[];
    last_delivery_at: string | null;
  };
  recent_projects: ClientProject[];
}

/** The admin's client file — the same history plus what only the office sees. */
export interface AdminClientOverview {
  client: Client;
  stats: {
    by_status: Partial<Record<ProjectStatus, number>>;
    total_pages: number;
    total_words: number;
    uninvoiced_projects: number;
    billing: BillingTotal[];
    last_delivery_at: string | null;
  };
  projects: ClientProject[];
  invoices: Invoice[];
  quote_requests: QuoteRequest[];
}

export type TemplateKind = "letterhead" | "stamp";

export type PlacementPages = "all" | "first" | "last";

/**
 * Which pages a seal or letterhead goes on for ONE document: a preset, or a page list
 * such as "1-3,5" (2026-11-14) — the target pages of a file that also carries its
 * source. Same rule as `App\Support\PlacementConfig::pages()`.
 */
export type PageSpec = PlacementPages | (string & {});

/** A font file the office uploaded (letterheads page, «الخطوط»). */
export interface DocumentFont {
  id: number;
  family: string;
  bold: boolean;
  italic: boolean;
  has_arabic: boolean;
  original_name: string;
  /** Ready once a conversion was seen to draw with it. */
  status: "pending" | "ready" | "failed";
  /** Updates a font the preview already listed: no new name appears. */
  replaces_installed: boolean;
  uploaded_by: string | null;
  created_at: string;
}

/**
 * What one delivered document carries — `App\Support\FileCertification`. A source
 * carries the seal alone, its target the letterhead too. Null on a file = the
 * project's own letterhead and seals.
 */
export interface FileCertificationData {
  letterhead_id: number | null;
  letterhead_pages: PageSpec;
  /** In the order they are drawn; [] = no seal. */
  stamp_ids: number[];
  /** Present only when the file's own look was changed — `lib/typography.ts`. */
  font?: string | null;
  font_size_delta?: number;
}

export type PlacementAnchor =
  | "top-left"
  | "top-center"
  | "top-right"
  | "middle-left"
  | "middle-center"
  | "middle-right"
  | "bottom-left"
  | "bottom-center"
  | "bottom-right";

export type PlacementLayer = "background" | "foreground";

/** Physical page geometry (mm) consumed unchanged by the merge job — see PlacementConfig.php. */
export interface Placement {
  pages: PlacementPages;
  anchor: PlacementAnchor;
  offset_x_mm: number;
  offset_y_mm: number;
  width_mm: number | null;
  opacity: number;
  layer: PlacementLayer;
  /** Letterheads only: the band their own header/footer artwork occupies (M9b). */
  content_top_mm?: number;
  content_bottom_mm?: number;
}

export interface LetterheadTemplate {
  id: number;
  name: string;
  kind: TemplateKind;
  kind_label: string;
  file_name: string;
  mime_type: "image" | "pdf";
  is_active: boolean;
  placement: Placement;
  in_use?: boolean;
  created_by?: { id: number; name: string };
  created_at: string;
}

export const TEMPLATE_KIND_LABELS: Record<TemplateKind, string> = {
  letterhead: "ترويسة",
  stamp: "ختم",
};

export const PLACEMENT_PAGES_LABELS: Record<PlacementPages, string> = {
  all: "كل الصفحات",
  first: "الصفحة الأولى",
  last: "الصفحة الأخيرة",
};

export const PLACEMENT_ANCHOR_LABELS: Record<PlacementAnchor, string> = {
  "top-left": "أعلى اليسار",
  "top-center": "أعلى الوسط",
  "top-right": "أعلى اليمين",
  "middle-left": "منتصف اليسار",
  "middle-center": "المنتصف",
  "middle-right": "منتصف اليمين",
  "bottom-left": "أسفل اليسار",
  "bottom-center": "أسفل الوسط",
  "bottom-right": "أسفل اليمين",
};

export const PLACEMENT_LAYER_LABELS: Record<PlacementLayer, string> = {
  background: "خلف النص",
  foreground: "فوق النص",
};

export type ProjectStatus =
  | "draft"
  | "available"
  | "claimed"
  | "delivered"
  | "in_review"
  | "revision_requested"
  | "approved"
  | "completed"
  | "archived"
  | "cancelled";

export type Priority = "normal" | "urgent" | "critical";

export interface ProjectFile {
  id: number;
  category: "source" | "reference" | "deliverable" | "final";
  /** Supporting documents only: the file this one hangs off (an ID and its certificate). */
  parent_file_id: number | null;
  /** Set when the file answers a document request — what makes it visible to the client. */
  document_request_id: number | null;
  /** The office rejected this one: still on the record, no longer the answer, and
   *  never shown to the translator. */
  superseded_at: string | null;
  original_name: string;
  mime_type: string | null;
  size_bytes: number;
  word_count: number | null;
  page_count: number | null;
  char_count: number | null;
  count_status: "pending" | "processing" | "done" | "failed" | "not_applicable";
  count_source: "auto" | "manual" | "ocr";
  version: number;
  /** Deliverables only: where each seal sits on THIS document (a missing seal = its template's). */
  stamp_placements: StampPositions | null;
  /** Deliverables only: the letterhead and seals THIS document carries; null = the project's. */
  certification?: FileCertificationData | null;
  uploaded_by?: { id: number; name: string } | null;
  /** Set instead of `uploaded_by` when the client supplied the file themselves. */
  uploaded_by_client?: { id: number; name: string } | null;
  attachments?: ProjectFile[];
  created_at: string;
}

export type DocumentKind = "identity" | "supporting";

export type DocumentRequestStatus = "pending" | "fulfilled" | "cancelled";

/** A document the office asked the client for — see App\Models\DocumentRequest. */
export interface DocumentRequest {
  id: number;
  project_file_id: number | null;
  /** The source file it is about, named the way the client named it. */
  file_name?: string | null;
  kind: DocumentKind;
  kind_label: string;
  status: DocumentRequestStatus;
  note: string | null;
  created_at: string;
  fulfilled_at: string | null;
  attachments?: ProjectFile[];
  /** Staff only (the portal included): asked from the portal by the translator. */
  raised_by_translator?: boolean;
  /** Staff only: who has to answer — the client, or someone in the office. */
  addressed_to?: "client" | "office";
  /** Staff only: the viewer raised it — a translator may withdraw only their own. */
  mine?: boolean;
  /** Office only — never served to the translator or the client. */
  requester_name?: string | null;
  addressee_name?: string | null;
}

/** A note the PM sent to the translator working on the file (2026-11-25). */
export interface ProjectNote {
  id: number;
  body: string;
  author_name?: string | null;
  /** The office's view only: who it went to. */
  translator_name?: string | null;
  /** When the translator first had it on screen; null = not yet. */
  read_at?: string | null;
  created_at: string;
  /** The portal only: first time this translator sees it. */
  is_new?: boolean;
}

export const DOCUMENT_KIND_LABELS: Record<DocumentKind, string> = {
  identity: "إثبات هوية",
  supporting: "مستند داعم",
};

/**
 * A per-document stamp position, always measured from the page's top-left corner in
 * millimetres — physical paper geometry, matching App\Support\PlacementConfig.
 *
 * Deliberately partial: it carries only what the translator decided by dragging. The
 * merge layers it over that seal's own template placement, so the seal keeps its true
 * physical size instead of being reset to a default.
 */
export interface StampPosition {
  anchor: "top-left";
  offset_x_mm: number;
  offset_y_mm: number;
  /** Which pages carry the seal; omitted means the stamp template decides. */
  pages?: PageSpec;
}

/**
 * One document's seal positions, keyed by stamp template id. A document can carry
 * several seals and each has its own spot; a seal with no entry sits where its
 * template says.
 */
export type StampPositions = Record<number, StampPosition>;

/** One billed project as it stood at issue — a snapshot, never live data. */
export interface InvoiceLineItem {
  project_id: number;
  code: string;
  title: string;
  pages: number | null;
  words: number | null;
}

export interface Invoice {
  id: number;
  number: string;
  client?: Client;
  total_pages: number;
  total_words: number | null;
  unit_price: string | null;
  amount: string;
  currency: string;
  notes: string | null;
  line_items: InvoiceLineItem[];
  issued_at: string;
  created_at: string;
}

/** A finished, not-yet-invoiced project — what a new invoice can bill. */
export interface BillableProject {
  id: number;
  code: string;
  title: string;
  pages: number | null;
  words: number | null;
  completed_at: string | null;
}

/** A row of the invoice dialog's client picker (GET /invoices/clients). */
export interface BillingClient {
  id: number;
  name: string;
  type: Client["type"];
  /** Finished projects waiting to be billed, as the viewer may bill them. */
  billable_count: number;
}

export interface Transition {
  id: number;
  from_status: ProjectStatus;
  from_label: string;
  to_status: ProjectStatus;
  to_label: string;
  note: string | null;
  actor: { id: number; name: string } | null;
  created_at: string;  /** Files attached to this transition — revision-request screenshots. */
  attachments?: ProjectFile[];
}

export interface Assignment {
  id: number;
  status: "active" | "delivered" | "withdrawn";
  claimed_at: string | null;
  delivered_at: string | null;
  work_seconds: number | null;
  withdraw_reason: string | null;
  translator?: { id: number; name: string };
  project?: Project;
}

export interface AppNotification {
  id: string;
  data: {
    type: string;
    project_id?: number;
    feedback_report_id?: number;
    code?: string;
    message: string;
  };
  read_at: string | null;
  created_at: string;
}

export interface Project {
  id: number;
  code: string;
  title: string;
  status: ProjectStatus;
  status_label: string;
  /** Started by the client from their own area, not by the office. */
  client_submitted?: boolean;
  priority: Priority;
  service_type: "certified" | "regular";
  country_code: string | null;
  declared_pages: number | null;
  total_words: number | null;
  total_pages: number | null;
  total_chars: number | null;
  /** Counted from the translator's delivered files (latest round); pages from
   *  the certified final PDFs once they exist. Null until a delivery. */
  delivered_words: number | null;
  delivered_pages: number | null;
  delivered_chars: number | null;
  deadline_at: string;
  is_late: boolean;
  instructions: string | null;
  quoted_amount: string | null;
  currency: string;
  published_at: string | null;
  completed_at: string | null;
  cancelled_at: string | null;
  cancel_reason: string | null;
  /** M9b: set while an approved project's letterhead merge is failing. */
  merge_error: string | null;
  merge_attempts: number;
  has_final_file?: boolean;
  created_at: string;
  client?: Client | null;
  source_language?: Language;
  target_language?: Language;
  /** Null on a client's own submission until a PM edits or publishes it. */
  creator?: { id: number; name: string } | null;
  letterhead?: LetterheadTemplate | null;
  /** The seals approval chose, in the order they are drawn; empty = unsealed. */
  stamps?: LetterheadTemplate[];
  files?: ProjectFile[];
  files_count?: number;
  source_files_count?: number;
  document_requests?: DocumentRequest[];
  /** True while any request is still open — the board's "waiting on the client" badge. */
  awaiting_documents?: boolean;
  assignment?: Assignment | null;
}

export const STATUS_LABELS: Record<ProjectStatus, string> = {
  draft: "مسودة",
  available: "متاح",
  claimed: "قيد التنفيذ",
  delivered: "تم التسليم",
  in_review: "قيد المراجعة",
  revision_requested: "مطلوب تعديل",
  approved: "معتمد",
  completed: "مكتمل",
  archived: "مؤرشف",
  cancelled: "ملغي",
};

export const STATUS_TONES: Record<ProjectStatus, "green" | "red" | "slate" | "violet" | "amber" | "blue"> = {
  draft: "slate",
  available: "blue",
  claimed: "amber",
  delivered: "violet",
  in_review: "amber",
  revision_requested: "red",
  approved: "violet",
  completed: "green",
  archived: "slate",
  cancelled: "red",
};

export const PRIORITY_LABELS: Record<Priority, string> = {
  normal: "عادي",
  urgent: "عاجل",
  critical: "حرج",
};

export const PRIORITY_TONES: Record<Priority, "slate" | "amber" | "red"> = {
  normal: "slate",
  urgent: "amber",
  critical: "red",
};

/* ── M13: quote requests from the public website ───────────────────────────── */

export type QuoteStatus =
  | "new"
  | "reviewing"
  | "quoted"
  | "accepted"
  | "declined"
  | "converted";

export interface QuoteRequestFile {
  id: number;
  original_name: string;
  mime_type: string | null;
  size_bytes: number;
  created_at: string;
}

/** Staff-facing shape — the full record, from `/quote-requests`. */
export interface QuoteRequest {
  id: number;
  reference: string;
  name: string;
  email: string;
  phone: string | null;
  organization: string | null;
  title: string;
  service_type: "certified" | "regular";
  priority: Priority;
  declared_pages: number | null;
  needed_by: string | null;
  details: string | null;
  status: QuoteStatus;
  status_label: string;
  quoted_amount: string | null;
  currency: string;
  turnaround_days: number | null;
  response_note: string | null;
  responded_at: string | null;
  ip_address: string | null;
  created_at: string;
  source_language?: Language | null;
  target_language?: Language | null;
  responder?: { id: number; name: string } | null;
  client?: Client | null;
  project?: { id: number; code: string; status: ProjectStatus; status_label: string } | null;
  files?: QuoteRequestFile[];
  files_count?: number;
}

/** Visitor-facing shape — from the unauthenticated `/public/quote-requests/{ref}`. */
export interface PublicQuoteRequest {
  reference: string;
  name: string;
  title: string;
  service_type: "certified" | "regular";
  priority: Priority;
  declared_pages: number | null;
  needed_by: string | null;
  status: QuoteStatus;
  status_label: string;
  status_hint: string;
  submitted_at: string;
  files_count: number;
  source_language?: Language | null;
  target_language?: Language | null;
  answered: boolean;
  quote: {
    amount: string;
    currency: string;
    turnaround_days: number | null;
    note: string | null;
    responded_at: string;
  } | null;
  project_code?: string;
}

export const QUOTE_STATUS_LABELS: Record<QuoteStatus, string> = {
  new: "جديد",
  reviewing: "قيد الدراسة",
  quoted: "تم إرسال العرض",
  accepted: "مقبول",
  declined: "مرفوض",
  converted: "تحوّل إلى مشروع",
};

export const QUOTE_STATUS_TONES: Record<QuoteStatus, "green" | "red" | "slate" | "violet" | "amber" | "blue"> = {
  new: "blue",
  reviewing: "amber",
  quoted: "violet",
  accepted: "green",
  declined: "red",
  converted: "slate",
};

/** The order a request walks through, for the visitor's progress trail. */
export const QUOTE_TRACK_STEPS: QuoteStatus[] = ["new", "reviewing", "quoted", "converted"];

export const COUNT_STATUS_LABELS: Record<ProjectFile["count_status"], string> = {
  pending: "بانتظار العد",
  processing: "جارِ العد…",
  done: "تم العد",
  failed: "فشل العد",
  not_applicable: "يتطلب عداً يدوياً",
};

/** A bug report or suggestion from the floating button (see FeedbackReportResource). */
export type FeedbackType = "bug" | "feature" | "improvement" | "question";
export type FeedbackPriority = "low" | "normal" | "high" | "critical";
export type FeedbackStatus = "open" | "in_progress" | "resolved" | "dismissed";

export interface FeedbackAttachment {
  index: number;
  name: string;
  mime: string;
  size: number;
  is_image: boolean;
}

export interface FeedbackReport {
  id: number;
  type: FeedbackType;
  priority: FeedbackPriority;
  status: FeedbackStatus;
  title: string;
  description: string;
  steps: string | null;
  expected: string | null;
  page_url: string | null;
  context: {
    user_agent?: string;
    viewport?: { width: number; height: number };
    screen?: { width: number; height: number; dpr: number };
    timezone?: string;
    errors?: { message: string; source?: string; at: string }[];
    requests?: { method: string; path: string; status: number; message: string; at: string }[];
    trail?: { path: string; at: string }[];
    [key: string]: unknown;
  };
  attachments: FeedbackAttachment[];
  admin_note: string | null;
  reporter?: { id: number; name: string } | null;
  resolver?: { id: number; name: string } | null;
  resolved_at: string | null;
  created_at: string;
  updated_at: string;
}
