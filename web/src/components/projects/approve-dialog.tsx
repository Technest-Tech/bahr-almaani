"use client";

import { useQuery } from "@tanstack/react-query";
import { useMemo, useState } from "react";
import { BadgeCheck, Stamp } from "lucide-react";
import { toast } from "sonner";
import { api, ApiError, renderedPdfUrl } from "@/lib/api";
import { type LetterheadTemplate, type Project } from "@/lib/types";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Skeleton } from "@/components/ui/skeleton";
import {
  certificationFromFile,
  certificationPayload,
  FileCertificationEditor,
  placementsPayload,
  problemOf,
  type CertifiableFile,
  type FileCertificationState,
} from "@/components/letterheads/file-certification";
import type { StampSurface } from "@/components/letterheads/stamp-positioner";
import { canonicalPages, surfacePageFor } from "@/lib/placement";
import { typographyFields } from "@/lib/typography";

interface Props {
  open: boolean;
  projectId: number | string;
  onClose: () => void;
  onApproved: () => void;
}

/**
 * Approval decides what every delivered file carries (M9), and since 2026-11-14 it
 * decides it **per file**.
 *
 * A round is a source and a target, and the office certifies them differently:
 * «السورس بيتختم بس بالختم بدون ليترهيد», while the target takes the letterhead and the
 * seal, or the letterhead alone. So the PM picks a file, chooses letterhead / seal /
 * both and the pages each goes on, drags each seal where it fits, then moves to the
 * next file. «بدون» is still there for work that goes out on the client's own paper.
 *
 * It opens on **what the translator already chose** (2026-10-29: the office read a
 * blank dialog as the translator's sealing never reaching the PM). A file delivered
 * before per-file choices existed opens on the seals the translator placed, else the
 * previous approval, else the default for its name — a file named like a source gets
 * the seal alone. Nothing defaults to «بدون», so a stray click can never produce an
 * uncertified final.
 */
export function ApproveDialog({ open, projectId, onClose, onApproved }: Props) {
  const [states, setStates] = useState<Record<string, FileCertificationState>>({});
  const [submitting, setSubmitting] = useState(false);
  // Both queries resolve after mount, so the choices are seeded once they have —
  // during render, not in an effect; the parent remounts the dialog per opening.
  const [seeded, setSeeded] = useState(false);

  const { data, isLoading } = useQuery({
    queryKey: ["letterheads", "active"],
    queryFn: () => api<{ data: LetterheadTemplate[] }>("/letterheads?active=1").then((r) => r.data),
    enabled: open,
  });

  const { data: project, isLoading: loadingProject } = useQuery({
    queryKey: ["project", projectId, "approve"],
    queryFn: () => api<{ data: Project }>(`/projects/${projectId}`).then((r) => r.data),
    enabled: open,
  });

  const letterheads = useMemo(() => data?.filter((t) => t.kind === "letterhead") ?? [], [data]);
  const stamps = useMemo(() => data?.filter((t) => t.kind === "stamp") ?? [], [data]);

  /** The newest round's deliverables — exactly the files the merge will certify. */
  const deliverables = useMemo(() => {
    const all = (project?.files ?? []).filter((f) => f.category === "deliverable");
    const latest = Math.max(0, ...all.map((f) => f.version));

    return all.filter((f) => f.version === latest);
  }, [project]);

  if (!seeded && data && project) {
    setSeeded(true);
    setStates(
      Object.fromEntries(
        deliverables.map((file) => [
          String(file.id),
          certificationFromFile(file, project, letterheads, stamps),
        ]),
      ),
    );
  }

  const files: CertifiableFile[] = deliverables.map((file) => ({
    key: String(file.id),
    name: file.original_name,
    pageCount: file.page_count,
  }));

  const translatorChose = deliverables.some(
    (file) => file.certification || Object.keys(file.stamp_placements ?? {}).length > 0,
  );
  const firstProblem = files
    .map((file) => ({ file, problem: states[file.key] ? problemOf(states[file.key]) : "—" }))
    .find((entry) => entry.problem !== null);
  const ready = seeded && files.length > 0 && !firstProblem;

  function loadSurface(file: CertifiableFile, state: FileCertificationState) {
    return async (pages: string): Promise<StampSurface> => {
      const query = new URLSearchParams();
      if (state.withLetterhead && state.letterheadId !== null) {
        query.set("letterhead_id", String(state.letterheadId));
        query.set("letterhead_pages", canonicalPages(state.letterheadPages) ?? "all");
      } else {
        query.set("without_letterhead", "1");
      }
      Object.entries(typographyFields(state.typography)).forEach(([field, value]) => {
        if (value !== null) query.set(field, String(value));
      });
      const page = surfacePageFor(pages);
      if (page !== null) query.set("page", String(page));

      const response = await api<{ data: StampSurface }>(
        `/projects/${projectId}/files/${file.key}/stamp-surface?${query}`,
      );

      return response.data;
    };
  }

  /** The file as approval would certify it — nothing is saved (ReviewController::preview). */
  function renderPreview(file: CertifiableFile, state: FileCertificationState): Promise<string> {
    const form = new FormData();
    form.append("certification", JSON.stringify(certificationPayload(state)));
    form.append("stamp_placements", JSON.stringify(placementsPayload(state)));

    return renderedPdfUrl(`/projects/${projectId}/files/${file.key}/preview`, form);
  }

  async function handleApprove() {
    if (!ready) return;
    setSubmitting(true);
    try {
      await api(`/projects/${projectId}/review/approve`, {
        method: "POST",
        json: {
          certification: Object.fromEntries(
            files.map((file) => [file.key, certificationPayload(states[file.key])]),
          ),
          stamp_placements: Object.fromEntries(
            files.map((file) => [file.key, placementsPayload(states[file.key])]),
          ),
        },
      });
      toast.success("تم الاعتماد — جارِ تجهيز الملفات النهائية");
      onApproved();
      onClose();
    } catch (err) {
      toast.error(
        err instanceof ApiError && err.errors
          ? Object.values(err.errors)[0][0]
          : err instanceof Error
            ? err.message
            : "حدث خطأ",
      );
      setSubmitting(false);
    }
  }

  return (
    <Dialog open={open} onOpenChange={(isOpen) => !isOpen && onClose()}>
      <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-4xl">
        <DialogHeader>
          <DialogTitle>اعتماد الترجمة وإنهاء الملفات</DialogTitle>
          <DialogDescription>
            اختر كل ملف، وحدد ما يحمله: ترويسة وختم، أو ختم فقط (للسورس)، أو ترويسة فقط — والصفحات
            التي يوضع عليها كلٌّ منهما. ثم انتقل إلى الملف التالي.
          </DialogDescription>
        </DialogHeader>

        {translatorChose && (
          <div className="flex gap-2.5 rounded-lg border border-primary/30 bg-primary/5 px-3.5 py-3 text-[13px]">
            <Stamp className="mt-0.5 size-4 shrink-0 text-primary" />
            <p>
              <span className="font-medium">اختيارات المترجم محددة أدناه</span> — الترويسة والأختام
              وصفحاتها ومواضعها لكل ملف. راجعها، وغيّر ما تشاء قبل الاعتماد.
            </p>
          </div>
        )}

        {loadingProject || !seeded ? (
          <Skeleton className="h-64 rounded-lg" />
        ) : files.length === 0 ? (
          <p className="rounded-lg border px-4 py-3 text-[13px] text-muted-foreground">
            لا توجد ملفات تسليم بعد.
          </p>
        ) : (
          <FileCertificationEditor
            files={files}
            value={states}
            onChange={(key, next) => setStates((current) => ({ ...current, [key]: next }))}
            letterheads={letterheads}
            stamps={stamps}
            loading={isLoading}
            disabled={submitting}
            loadSurface={loadSurface}
            renderPreview={renderPreview}
            surfaceKey={(file, state) =>
              [
                "project",
                projectId,
                "file",
                file.key,
                state.withLetterhead ? state.letterheadId : "none",
                state.withLetterhead ? canonicalPages(state.letterheadPages) : "",
                state.typography.font ?? "",
                state.typography.sizeDelta,
              ].join("-")
            }
          />
        )}

        <DialogFooter className="items-center gap-2">
          {firstProblem && seeded && files.length > 0 && (
            <p className="me-auto text-[12px] text-amber-700 dark:text-amber-400">
              {firstProblem.file.name}: {firstProblem.problem}
            </p>
          )}
          <Button type="button" variant="outline" onClick={onClose}>
            إلغاء
          </Button>
          <Button onClick={handleApprove} loading={submitting} disabled={!ready}>
            <BadgeCheck className="size-4" />
            اعتماد وإنهاء
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
