"use client";

import { useQuery } from "@tanstack/react-query";
import { useEffect, useRef, useState } from "react";
import {
  AlertTriangle,
  Check,
  ChevronLeft,
  ExternalLink,
  Eye,
  FileText,
  Loader2,
  Minus,
  Plus,
  RotateCcw,
  Type,
} from "lucide-react";
import type {
  FileCertificationData,
  LetterheadTemplate,
  PageSpec,
  ProjectFile,
  StampPosition,
} from "@/lib/types";
import { api } from "@/lib/api";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { Skeleton } from "@/components/ui/skeleton";
import { TemplatePicker } from "@/components/letterheads/template-picker";
import {
  StampPlacementButton,
  StampPlacementDialog,
} from "@/components/letterheads/stamp-placement-dialog";
import type { StampSurface } from "@/components/letterheads/stamp-positioner";
import { canonicalPages, pageList } from "@/lib/placement";
import {
  canRestyle,
  isOwnTypography,
  MAX_SIZE_DELTA,
  MIN_SIZE_DELTA,
  OWN_TYPOGRAPHY,
  sameTypography,
  sizeLabel,
  typographyFields,
  typographyLabel,
  type Typography,
} from "@/lib/typography";
import { cn } from "@/lib/utils";

/**
 * What one delivered document carries, as the dialogs edit it.
 *
 * Asked for 2026-11-14: a round is a source and a target, and they are certified
 * differently — «السورس بيتختم بس بالختم بدون ليترهيد», the target takes the letterhead
 * and the seal, or the letterhead alone — each on its own pages. So the translator
 * (at delivery) and the PM (at approval) pick a file, choose letterhead / seal / both
 * and the pages, then move on to the next file.
 *
 * `withLetterhead` / `withStamp` are kept apart from the ids so a choice of mode
 * survives before its template is picked. Pages are kept as typed and only made
 * canonical when sent, so a half-typed list is not rewritten under the cursor.
 */
export interface FileCertificationState {
  withLetterhead: boolean;
  letterheadId: number | null;
  letterheadPages: PageSpec;
  withStamp: boolean;
  /** In the order they are drawn. */
  stampIds: number[];
  /** Per seal: the pages it goes on. */
  stampPages: Record<number, PageSpec>;
  /** Per seal: where it sits; null or missing = its template's own position. */
  positions: Record<number, StampPosition | null>;
  /** The font and size chosen in the preview, for the whole file. */
  typography: Typography;
}

export interface CertifiableFile {
  key: string;
  name: string;
  /** When known — a stored file's count, before the letterhead repaginates it. */
  pageCount?: number | null;
}

type Mode = "both" | "stamp" | "letterhead" | "none";

const MODES: { key: Mode; title: string; hint: string }[] = [
  { key: "both", title: "ترويسة وختم", hint: "الترجمة (التارجت)" },
  { key: "stamp", title: "ختم فقط", hint: "الأصل (السورس) — بدون ترويسة" },
  { key: "letterhead", title: "ترويسة فقط", hint: "بدون ختم" },
  { key: "none", title: "بدون", hint: "PDF عادي دون اعتماد" },
];

export function modeOf(state: FileCertificationState): Mode {
  if (state.withLetterhead && state.withStamp) return "both";
  if (state.withStamp) return "stamp";
  if (state.withLetterhead) return "letterhead";

  return "none";
}

export const MODE_LABELS: Record<Mode, string> = {
  both: "ترويسة وختم",
  stamp: "ختم فقط",
  letterhead: "ترويسة فقط",
  none: "بدون اعتماد",
};

/** How a stored choice reads on the project page: «ختم فقط», «ترويسة وختم». */
export function certificationLabel(data: FileCertificationData): string {
  if (data.letterhead_id !== null && data.stamp_ids.length > 0) return MODE_LABELS.both;
  if (data.stamp_ids.length > 0) return MODE_LABELS.stamp;
  if (data.letterhead_id !== null) return MODE_LABELS.letterhead;

  return MODE_LABELS.none;
}

const SOURCE_NAME = /source|\bsrc\b|سورس|مصدر|الأصل|الاصل|original/i;
const TARGET_STAMP = /target|تارجت|ترجم/i;

/** A file named like the client's original — «source.pdf», «سورس» — is a source. */
export function looksLikeSource(name: string): boolean {
  return SOURCE_NAME.test(name);
}

/**
 * The seal a file of this role most likely takes: each owner has a source seal and a
 * target seal, named so; failing a match, the first seal not named for the other role.
 */
function stampFor(stamps: LetterheadTemplate[], source: boolean): LetterheadTemplate | undefined {
  const matches = (stamp: LetterheadTemplate) =>
    source ? SOURCE_NAME.test(stamp.name) : TARGET_STAMP.test(stamp.name);
  const other = (stamp: LetterheadTemplate) =>
    source ? TARGET_STAMP.test(stamp.name) : SOURCE_NAME.test(stamp.name);

  return stamps.find(matches) ?? stamps.find((stamp) => !other(stamp)) ?? stamps[0];
}

/** Where a fresh file starts: a source with its seal alone, anything else letterhead + seal. */
export function defaultCertification(
  name: string,
  letterheads: LetterheadTemplate[],
  stamps: LetterheadTemplate[],
): FileCertificationState {
  const source = looksLikeSource(name);
  const stamp = stampFor(stamps, source);

  // Only what exists: an office with no seal yet must not open on a file that cannot
  // be delivered until one is picked.
  return {
    withLetterhead: !source && letterheads.length > 0,
    letterheadId: letterheads[0]?.id ?? null,
    letterheadPages: "all",
    withStamp: stamp !== undefined,
    stampIds: stamp ? [stamp.id] : [],
    stampPages: stamp ? { [stamp.id]: stamp.placement.pages } : {},
    positions: {},
    typography: OWN_TYPOGRAPHY,
  };
}

/** A stored position, minus its pages (kept beside it) — null when nothing was dragged. */
function positionOnly(stored: Partial<StampPosition> | undefined): StampPosition | null {
  if (!stored || stored.offset_x_mm === undefined || stored.offset_y_mm === undefined) return null;

  return { anchor: "top-left", offset_x_mm: stored.offset_x_mm, offset_y_mm: stored.offset_y_mm };
}

/**
 * The state a stored deliverable opens on at approval: its own certification (the
 * translator's, or a previous approval's) when it has one; for a file delivered before
 * there was one, the seals the translator placed, then the project's previous approval,
 * then the default for its name.
 */
export function certificationFromFile(
  file: ProjectFile,
  project: { letterhead?: { id: number } | null; stamps?: { id: number }[] },
  letterheads: LetterheadTemplate[],
  stamps: LetterheadTemplate[],
): FileCertificationState {
  const stored = (file.stamp_placements ?? {}) as Record<number, Partial<StampPosition>>;
  const known = (id: number) => stamps.some((stamp) => stamp.id === id);
  const template = (id: number) => stamps.find((stamp) => stamp.id === id);
  const fallbackLetterhead = letterheads[0]?.id ?? null;
  const previousLetterhead =
    letterheads.find((t) => t.id === project.letterhead?.id)?.id ?? null;

  const build = (letterheadId: number | null, stampIds: number[], withLetterhead: boolean) => {
    const ids = stampIds.filter(known);

    return {
      withLetterhead,
      letterheadId: letterheadId ?? fallbackLetterhead,
      letterheadPages: file.certification?.letterhead_pages ?? "all",
      withStamp: ids.length > 0,
      stampIds: ids,
      stampPages: Object.fromEntries(
        ids.map((id) => [id, stored[id]?.pages ?? template(id)?.placement.pages ?? "last"]),
      ),
      positions: Object.fromEntries(ids.map((id) => [id, positionOnly(stored[id])])),
      typography: {
        font: file.certification?.font ?? null,
        sizeDelta: file.certification?.font_size_delta ?? 0,
      },
    } satisfies FileCertificationState;
  };

  const own = file.certification;
  if (own) {
    const letterheadId = letterheads.some((t) => t.id === own.letterhead_id)
      ? own.letterhead_id
      : null;

    return build(letterheadId, own.stamp_ids, own.letterhead_id !== null);
  }

  const placed = Object.keys(stored).map(Number).filter(known);
  if (placed.length > 0) {
    return build(previousLetterhead, placed, true);
  }

  const previousStamps = (project.stamps ?? []).map((stamp) => stamp.id).filter(known);
  if (previousLetterhead !== null || previousStamps.length > 0) {
    return build(previousLetterhead, previousStamps, previousLetterhead !== null);
  }

  return defaultCertification(file.original_name, letterheads, stamps);
}

/** Why a file cannot be certified as chosen yet, or null when it is ready. */
export function problemOf(state: FileCertificationState): string | null {
  if (state.withLetterhead && state.letterheadId === null) return "اختر الترويسة";
  if (state.withLetterhead && canonicalPages(state.letterheadPages) === null)
    return "صفحات الترويسة غير صحيحة";
  if (state.withStamp && state.stampIds.length === 0) return "اختر ختماً";
  if (
    state.withStamp &&
    state.stampIds.some((id) => canonicalPages(state.stampPages[id] ?? "last") === null)
  )
    return "صفحات الختم غير صحيحة";

  return null;
}

/** The wire shape — `App\Support\FileCertification`. */
export function certificationPayload(state: FileCertificationState): FileCertificationData {
  return {
    letterhead_id: state.withLetterhead ? state.letterheadId : null,
    letterhead_pages: canonicalPages(state.letterheadPages) ?? "all",
    stamp_ids: state.withStamp ? state.stampIds : [],
    // A file certified with nothing goes out as a plain PDF in its own look: its
    // preview is off, so a font chosen before that would go out unseen.
    ...(modeOf(state) === "none" ? {} : typographyFields(state.typography)),
  };
}

/**
 * Every seal on the file with its pages, and its position when one was dragged. Sent
 * whole, so a seal put back at its template position loses the old one.
 */
export function placementsPayload(
  state: FileCertificationState,
): Record<number, Partial<StampPosition>> {
  if (!state.withStamp) return {};

  return Object.fromEntries(
    state.stampIds.map((id) => [
      id,
      {
        ...(state.positions[id] ?? {}),
        pages: canonicalPages(state.stampPages[id] ?? "last") ?? "last",
      },
    ]),
  );
}

/**
 * The window itself: the files down one side, the chosen file's letterhead, seals and
 * pages on the other, and «الملف التالي» to walk through them in order.
 *
 * It is the same window for the translator and the PM (asked 2026-11-14: «نفس الويندوز
 * بتاع الاختام عند المترجم نفس اللي عند الاداره»), and «معاينة» renders the chosen
 * file exactly as it will be certified — the office had stamped as a translator and,
 * seeing an unstamped file, concluded the stamping did nothing: the seal is only
 * burned in when the PM approves, so the window now shows what that will produce.
 *
 * Since 2026-12-16 the preview is also where the look is fixed: for a Word file it
 * carries the font and the size, re-renders on each change, and «تم» keeps them on the
 * file — the final is converted with the same two values, so it comes out as shown.
 */
export function FileCertificationEditor({
  files,
  value,
  onChange,
  letterheads,
  stamps,
  loading,
  disabled,
  assetPath,
  emptyHint = true,
  loadSurface,
  surfaceKey,
  renderPreview,
  previewNote,
}: {
  files: CertifiableFile[];
  value: Record<string, FileCertificationState>;
  onChange: (key: string, next: FileCertificationState) => void;
  letterheads: LetterheadTemplate[];
  stamps: LetterheadTemplate[];
  loading: boolean;
  disabled?: boolean;
  /** The portal reads template images through its own route. */
  assetPath?: (id: number) => string;
  emptyHint?: boolean;
  /** The page image a seal is dragged on, for this file as currently chosen. */
  loadSurface: (
    file: CertifiableFile,
    state: FileCertificationState,
  ) => (pages: PageSpec) => Promise<StampSurface>;
  /** Identifies that page image, so two files or two letterhead choices never share one. */
  surfaceKey: (file: CertifiableFile, state: FileCertificationState) => string;
  /** The file rendered as chosen — an object URL to a PDF. Omit to hide «معاينة». */
  renderPreview?: (file: CertifiableFile, state: FileCertificationState) => Promise<string>;
  /** Shown under the preview — the translator's carries a draft watermark. */
  previewNote?: string;
}) {
  const [selectedKey, setSelectedKey] = useState<string | null>(files[0]?.key ?? null);
  const [positioning, setPositioning] = useState<LetterheadTemplate | null>(null);
  // The render is fixed when «معاينة» is clicked, so changing the choice afterwards
  // never swaps the PDF under the person reading it.
  const [preview, setPreview] = useState<{
    key: string;
    file: CertifiableFile;
    state: FileCertificationState;
  } | null>(null);

  const selectedIndex = Math.max(
    0,
    files.findIndex((file) => file.key === selectedKey),
  );
  const file = files[selectedIndex];
  const state = file ? value[file.key] : undefined;
  const next = files[selectedIndex + 1];
  const stampAssetPath = assetPath ?? ((id: number) => `/letterheads/${id}/asset`);

  if (!file || !state) return null;

  const update = (patch: Partial<FileCertificationState>) => onChange(file.key, { ...state, ...patch });

  function chooseMode(mode: Mode) {
    const withLetterhead = mode === "both" || mode === "letterhead";
    const withStamp = mode === "both" || mode === "stamp";
    const patch: Partial<FileCertificationState> = { withLetterhead, withStamp };

    if (withLetterhead && state!.letterheadId === null && letterheads[0]) {
      patch.letterheadId = letterheads[0].id;
    }

    // Choosing a seal mode with no seal picked yet picks the likeliest one, so the
    // file is ready the moment its mode is.
    if (withStamp && state!.stampIds.length === 0) {
      const stamp = stampFor(stamps, mode === "stamp");
      if (stamp) {
        patch.stampIds = [stamp.id];
        patch.stampPages = { ...state!.stampPages, [stamp.id]: stamp.placement.pages };
      }
    }

    update(patch);
  }

  function toggleStamp(id: number) {
    const chosen = state!.stampIds.includes(id);
    const stamp = stamps.find((t) => t.id === id);

    update({
      stampIds: chosen ? state!.stampIds.filter((other) => other !== id) : [...state!.stampIds, id],
      stampPages:
        chosen || state!.stampPages[id] !== undefined
          ? state!.stampPages
          : { ...state!.stampPages, [id]: stamp?.placement.pages ?? "last" },
    });
  }

  const chosenStamps = state.stampIds
    .map((id) => stamps.find((t) => t.id === id))
    .filter((t): t is LetterheadTemplate => !!t);
  const mode = modeOf(state);

  return (
    <div className="grid gap-4 md:grid-cols-[13rem_minmax(0,1fr)]">
      <nav aria-label="الملفات" className="flex gap-2 overflow-x-auto pb-1 md:flex-col md:overflow-visible">
        {files.map((item, index) => {
          const itemState = value[item.key];
          const problem = itemState ? problemOf(itemState) : null;
          const active = item.key === file.key;

          return (
            <button
              key={item.key}
              type="button"
              onClick={() => setSelectedKey(item.key)}
              aria-current={active ? "true" : undefined}
              className={cn(
                "flex min-w-44 items-start gap-2 rounded-lg border px-3 py-2 text-start transition-colors md:min-w-0",
                active ? "border-primary bg-primary/5" : "hover:bg-muted",
              )}
            >
              <span
                className={cn(
                  "mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold",
                  problem
                    ? "bg-amber-500/15 text-amber-700 dark:text-amber-400"
                    : "bg-primary text-primary-foreground",
                )}
              >
                {problem ? (index + 1).toLocaleString("ar-EG") : <Check className="size-3" />}
              </span>
              <span className="min-w-0 flex-1">
                <span className="block truncate text-[13px] font-medium" title={item.name}>
                  {item.name}
                </span>
                <span
                  className={cn(
                    "block truncate text-[11px]",
                    problem ? "text-amber-700 dark:text-amber-400" : "text-muted-foreground",
                  )}
                >
                  {problem ?? (itemState ? MODE_LABELS[modeOf(itemState)] : "")}
                </span>
              </span>
            </button>
          );
        })}
      </nav>

      <div className="min-w-0 space-y-5">
        <div className="flex items-center gap-2 rounded-lg bg-muted/50 px-3 py-2">
          <FileText className="size-4 shrink-0 text-muted-foreground" />
          <span className="min-w-0 flex-1 truncate text-[13px] font-medium" title={file.name}>
            {file.name}
          </span>
          {file.pageCount ? (
            <span className="shrink-0 text-[12px] text-muted-foreground">
              {file.pageCount.toLocaleString("ar-EG")} صفحة
            </span>
          ) : null}
          {renderPreview && (
            <Button
              type="button"
              size="sm"
              variant="secondary"
              disabled={disabled || mode === "none" || problemOf(state) !== null}
              title={
                mode === "none"
                  ? "لا ترويسة ولا ختم على هذا الملف"
                  : (problemOf(state) ?? "الملف بالترويسة والأختام كما سيصدر")
              }
              onClick={() =>
                setPreview({
                  key: file.key,
                  file,
                  state,
                })
              }
            >
              <Eye className="size-4" />
              {canRestyle(file.name) ? "معاينة وضبط الخط" : "معاينة"}
            </Button>
          )}
        </div>

        {mode !== "none" && typographyLabel(state.typography) && (
          <p className="flex items-center gap-1.5 text-[13px]">
            <Type className="size-4 shrink-0 text-muted-foreground" />
            <span className="text-muted-foreground">الخط:</span>
            <span className="min-w-0 flex-1 truncate font-medium">{typographyLabel(state.typography)}</span>
            <Button
              type="button"
              size="sm"
              variant="ghost"
              disabled={disabled}
              onClick={() => update({ typography: OWN_TYPOGRAPHY })}
            >
              <RotateCcw className="size-3.5" />
              خط الملف الأصلي
            </Button>
          </p>
        )}

        <section className="space-y-2">
          <h3 className="text-sm font-semibold">ماذا يحمل هذا الملف؟</h3>
          <div className="grid grid-cols-2 gap-2 lg:grid-cols-4">
            {MODES.map((option) => (
              <button
                key={option.key}
                type="button"
                disabled={disabled}
                aria-pressed={mode === option.key}
                onClick={() => chooseMode(option.key)}
                className={cn(
                  "rounded-lg border px-3 py-2 text-start transition-colors",
                  mode === option.key
                    ? "border-primary bg-primary/10 ring-1 ring-primary/30"
                    : "hover:bg-muted",
                )}
              >
                <span className="block text-[13px] font-medium">{option.title}</span>
                <span className="block text-[11px] text-muted-foreground">{option.hint}</span>
              </button>
            ))}
          </div>
        </section>

        {state.withLetterhead && (
          <section className="space-y-3">
            {letterheads.length !== 1 && (
              <TemplatePicker
                kind="letterhead"
                title="الترويسة"
                templates={letterheads}
                loading={loading}
                selectedId={state.letterheadId}
                onSelect={(id) => update({ letterheadId: id })}
                assetPath={assetPath}
                emptyHint={emptyHint}
              />
            )}
            <PagesPicker
              label={letterheads.length === 1 ? `صفحات الترويسة (${letterheads[0].name})` : "صفحات الترويسة"}
              value={state.letterheadPages}
              pageCount={file.pageCount}
              disabled={disabled}
              onChange={(pages) => update({ letterheadPages: pages })}
            />
          </section>
        )}

        {state.withStamp && (
          <section className="space-y-3">
            <TemplatePicker
              kind="stamp"
              title="الأختام"
              templates={stamps}
              loading={loading}
              selectedIds={state.stampIds}
              onSelect={toggleStamp}
              assetPath={assetPath}
              emptyHint={emptyHint}
            />

            {chosenStamps.length > 0 && (
              <ul className="divide-y rounded-lg border">
                {chosenStamps.map((stamp) => (
                  <li key={stamp.id} className="space-y-2 px-3 py-2.5">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="min-w-0 flex-1 truncate text-[13px] font-medium">
                        {stamp.name}
                      </span>
                      <StampPlacementButton
                        value={state.positions[stamp.id] ?? null}
                        onClick={() => setPositioning(stamp)}
                        disabled={disabled || canonicalPages(state.stampPages[stamp.id] ?? "last") === null}
                      />
                    </div>
                    <PagesPicker
                      label="صفحات الختم"
                      value={state.stampPages[stamp.id] ?? stamp.placement.pages}
                      pageCount={file.pageCount}
                      disabled={disabled}
                      onChange={(pages) =>
                        update({ stampPages: { ...state.stampPages, [stamp.id]: pages } })
                      }
                    />
                  </li>
                ))}
              </ul>
            )}
          </section>
        )}

        {mode === "none" && (
          <p className="rounded-lg border px-3 py-2.5 text-[13px] text-muted-foreground">
            سيصدر هذا الملف كـ PDF عادي، بدون ترويسة وبدون ختم.
          </p>
        )}

        {next && (
          <div className="flex justify-end">
            <Button type="button" variant="outline" size="sm" onClick={() => setSelectedKey(next.key)}>
              <span className="max-w-56 truncate">الملف التالي: {next.name}</span>
              <ChevronLeft className="size-4" />
            </Button>
          </div>
        )}
      </div>

      {preview && renderPreview && (
        <PreviewDialog
          title={`معاينة — ${preview.file.name}`}
          note={previewNote}
          initial={preview.state.typography}
          adjustable={canRestyle(preview.file.name)}
          load={(typography) => renderPreview(preview.file, { ...preview.state, typography })}
          onDone={(typography) => {
            onChange(preview.key, { ...preview.state, typography });
            setPreview(null);
          }}
          onClose={() => setPreview(null)}
        />
      )}

      {positioning && (
        <StampPlacementDialog
          open
          onClose={() => setPositioning(null)}
          stamp={positioning}
          stampAssetPath={stampAssetPath}
          loadSurface={loadSurface(file, state)}
          surfaceKey={surfaceKey(file, state)}
          value={state.positions[positioning.id] ?? null}
          fixedPages={canonicalPages(state.stampPages[positioning.id] ?? "last") ?? "last"}
          onSave={(saved) =>
            update({ positions: { ...state.positions, [positioning.id]: positionOnly(saved ?? undefined) } })
          }
          others={chosenStamps
            .filter((stamp) => stamp.id !== positioning.id)
            .map((stamp) => ({
              stamp,
              position: {
                ...(state.positions[stamp.id] ?? {}),
                pages: canonicalPages(state.stampPages[stamp.id] ?? "last") ?? "last",
              } as StampPosition,
            }))}
          title={`موضع ${positioning.name} — ${file.name}`}
        />
      )}
    </div>
  );
}

/** Wait for the choice to settle: each render is a full conversion on the server. */
const RENDER_DELAY_MS = 600;

/**
 * The rendered file in a frame and, for a Word file, the font and size it is set in.
 *
 * Every change renders again through the same path the final takes. «تم» waits for the
 * render of the current choice, so nobody confirms a look they have not been shown.
 */
function PreviewDialog({
  title,
  note,
  initial,
  adjustable,
  load,
  onDone,
  onClose,
}: {
  title: string;
  note?: string;
  initial: Typography;
  adjustable: boolean;
  load: (typography: Typography) => Promise<string>;
  onDone: (typography: Typography) => void;
  onClose: () => void;
}) {
  const [choice, setChoice] = useState(initial);
  const [attempt, setAttempt] = useState(0);
  const { data: offered = [] } = useQuery({
    queryKey: ["document-fonts"],
    queryFn: () => api<{ data: string[] }>("/document-fonts").then((r) => r.data),
    enabled: adjustable,
  });
  // A font chosen earlier stays visible even if it has been removed since.
  const fonts = choice.font && !offered.includes(choice.font) ? [...offered, choice.font] : offered;
  const [shown, setShown] = useState<{ choice: Typography; url: string } | null>(null);
  const [failed, setFailed] = useState<{ choice: Typography; message: string } | null>(null);
  // Going back to a look already rendered is instant; all are released on close.
  const rendered = useRef(new Map<string, string>());
  const loadRef = useRef(load);

  useEffect(() => {
    const urls = rendered.current;

    return () => {
      urls.forEach((url) => URL.revokeObjectURL(url));
      urls.clear();
    };
  }, []);

  useEffect(() => {
    const key = `${choice.font ?? ""}|${choice.sizeDelta}`;
    const known = rendered.current.get(key);
    let live = true;

    const timer = setTimeout(
      () => {
        if (known) {
          setShown({ choice, url: known });
          return;
        }

        loadRef
          .current(choice)
          .then((url) => {
            if (!live) {
              URL.revokeObjectURL(url);
              return;
            }
            rendered.current.set(key, url);
            setShown({ choice, url });
          })
          .catch((err: unknown) => {
            if (live)
              setFailed({
                choice,
                message: err instanceof Error ? err.message : "تعذر إنشاء المعاينة",
              });
          });
      },
      known || sameTypography(choice, initial) ? 0 : RENDER_DELAY_MS,
    );

    return () => {
      live = false;
      clearTimeout(timer);
    };
  }, [choice, attempt, initial]);

  const ready = shown !== null && sameTypography(shown.choice, choice);
  const error = !ready && failed && sameTypography(failed.choice, choice) ? failed.message : null;

  function choose(next: Typography) {
    setFailed(null);
    setChoice(next);
  }

  return (
    <Dialog open onOpenChange={(isOpen) => !isOpen && onClose()}>
      <DialogContent className="max-h-[95vh] overflow-y-auto sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle className="truncate">{title}</DialogTitle>
          <DialogDescription>
            {note ?? "هذا هو الملف كما سيصدر بالترويسة والأختام والصفحات التي اخترتها."}
          </DialogDescription>
        </DialogHeader>

        {adjustable ? (
          <div className="flex flex-wrap items-center gap-x-5 gap-y-2 rounded-lg border bg-muted/30 px-3 py-2">
            <div className="flex items-center gap-2">
              <span className="text-[13px] font-medium">الخط</span>
              <Select
                value={choice.font ?? "own"}
                onValueChange={(value) => choose({ ...choice, font: value === "own" ? null : value })}
              >
                <SelectTrigger size="sm" className="min-w-44" aria-label="الخط">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="own">خط الملف الأصلي</SelectItem>
                  {fonts.map((font) => (
                    <SelectItem key={font} value={font}>
                      {font}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>

            <div className="flex items-center gap-1.5">
              <span className="me-0.5 text-[13px] font-medium">الحجم</span>
              <Button
                type="button"
                size="icon-sm"
                variant="outline"
                aria-label="تصغير الخط"
                disabled={choice.sizeDelta <= MIN_SIZE_DELTA}
                onClick={() => choose({ ...choice, sizeDelta: choice.sizeDelta - 1 })}
              >
                <Minus className="size-4" />
              </Button>
              <span className="min-w-16 text-center text-[13px] tabular-nums" aria-live="polite">
                {sizeLabel(choice.sizeDelta)}
              </span>
              <Button
                type="button"
                size="icon-sm"
                variant="outline"
                aria-label="تكبير الخط"
                disabled={choice.sizeDelta >= MAX_SIZE_DELTA}
                onClick={() => choose({ ...choice, sizeDelta: choice.sizeDelta + 1 })}
              >
                <Plus className="size-4" />
              </Button>
            </div>

            {!isOwnTypography(choice) && (
              <Button type="button" size="sm" variant="ghost" onClick={() => choose(OWN_TYPOGRAPHY)}>
                <RotateCcw className="size-3.5" />
                كما في الملف
              </Button>
            )}
          </div>
        ) : (
          <p className="text-[12px] text-muted-foreground">
            تغيير الخط والحجم متاح لملفات Word ‏(docx) فقط.
          </p>
        )}

        {error ? (
          <div className="flex flex-wrap items-center gap-3 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-[13px]">
            <span className="min-w-0 flex-1">{error}</span>
            <Button
              type="button"
              size="sm"
              variant="outline"
              onClick={() => {
                setFailed(null);
                setAttempt((n) => n + 1);
              }}
            >
              إعادة المحاولة
            </Button>
          </div>
        ) : shown ? (
          <div className="space-y-2">
            <a
              href={shown.url}
              target="_blank"
              rel="noopener"
              className="inline-flex items-center gap-1 text-[13px] text-primary hover:underline"
            >
              <ExternalLink className="size-3.5" />
              فتح في تبويب جديد
            </a>
            <div className="relative">
              <iframe
                src={shown.url}
                title={title}
                className="h-[62vh] w-full rounded-lg border bg-muted/30"
              />
              {!ready && (
                <div className="absolute inset-0 flex items-center justify-center gap-2 rounded-lg bg-background/80 text-[13px] font-medium">
                  <Loader2 className="size-4 animate-spin" />
                  جارٍ تحديث المعاينة…
                </div>
              )}
            </div>
          </div>
        ) : (
          <div className="space-y-2">
            <p className="text-[13px] text-muted-foreground">جارٍ تجهيز المعاينة…</p>
            <Skeleton className="h-[62vh] w-full rounded-lg" />
          </div>
        )}

        {adjustable && (
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>
              إلغاء
            </Button>
            <Button type="button" disabled={!ready} onClick={() => onDone(choice)}>
              <Check className="size-4" />
              تم
            </Button>
          </DialogFooter>
        )}
      </DialogContent>
    </Dialog>
  );
}

const PRESETS: { key: PageSpec; label: string }[] = [
  { key: "all", label: "كل الصفحات" },
  { key: "first", label: "الأولى" },
  { key: "last", label: "الأخيرة" },
];

const isPreset = (value: PageSpec) => value === "all" || value === "first" || value === "last";

/** All / first / last, or «صفحات محددة» with a typed list such as «1-3، 5». */
function PagesPicker({
  label,
  value,
  onChange,
  pageCount,
  disabled,
}: {
  label: string;
  value: PageSpec;
  onChange: (next: PageSpec) => void;
  pageCount?: number | null;
  disabled?: boolean;
}) {
  const custom = !isPreset(value);
  const list = custom ? pageList(value) : null;
  const beyond = list && pageCount ? list.filter((page) => page > pageCount) : [];

  return (
    <div className="space-y-1.5">
      <div className="flex flex-wrap items-center gap-1.5">
        <span className="me-1 text-[12px] font-medium text-muted-foreground">{label}:</span>
        {PRESETS.map((preset) => (
          <button
            key={preset.key}
            type="button"
            disabled={disabled}
            onClick={() => onChange(preset.key)}
            className={cn(
              "rounded-md border px-2.5 py-0.5 text-[12px] transition-colors",
              value === preset.key
                ? "border-primary bg-primary/10 font-medium text-primary"
                : "hover:bg-muted",
            )}
          >
            {preset.label}
          </button>
        ))}
        <button
          type="button"
          disabled={disabled}
          onClick={() => !custom && onChange("")}
          className={cn(
            "rounded-md border px-2.5 py-0.5 text-[12px] transition-colors",
            custom ? "border-primary bg-primary/10 font-medium text-primary" : "hover:bg-muted",
          )}
        >
          صفحات محددة
        </button>
      </div>

      {custom && (
        <div className="space-y-1">
          <Input
            value={value}
            autoFocus={value === ""}
            disabled={disabled}
            onChange={(event) => onChange(event.target.value)}
            placeholder="مثال: 1-3، 5"
            aria-invalid={value !== "" && list === null}
            className="h-8 max-w-56 text-[13px]"
          />
          {value !== "" && list === null ? (
            <p className="text-[11px] text-destructive">اكتب أرقام صفحات مثل 1-3، 5</p>
          ) : beyond.length > 0 ? (
            <p className="flex items-center gap-1 text-[11px] text-amber-700 dark:text-amber-400">
              <AlertTriangle className="size-3" />
              الملف {pageCount!.toLocaleString("ar-EG")} صفحة — لن يُوضع شيء على الصفحة{" "}
              {beyond.map((page) => page.toLocaleString("ar-EG")).join("، ")}
            </p>
          ) : (
            <p className="text-[11px] text-muted-foreground">
              أرقام الصفحات في الملف النهائي، مفصولة بفاصلة، والمدى بشرطة.
            </p>
          )}
        </div>
      )}
    </div>
  );
}
