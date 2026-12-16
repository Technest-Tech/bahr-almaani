"use client";

import { useQuery } from "@tanstack/react-query";
import { useMemo, useState } from "react";
import { Send } from "lucide-react";
import { api, apiForm, renderedPdfUrl } from "@/lib/api";
import {
  type FileCertificationData,
  type LetterheadTemplate,
  type StampPosition,
} from "@/lib/types";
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
  certificationPayload,
  defaultCertification,
  FileCertificationEditor,
  placementsPayload,
  problemOf,
  type CertifiableFile,
  type FileCertificationState,
} from "@/components/letterheads/file-certification";
import type { StampSurface } from "@/components/letterheads/stamp-positioner";
import { canonicalPages, surfacePageFor } from "@/lib/placement";
import { typographyFields } from "@/lib/typography";

const portalAssetPath = (id: number) => `/portal/templates/${id}/asset`;

/** The font and size chosen in the preview — they move the text, so every render needs them. */
function appendTypography(form: FormData, state: FileCertificationState) {
  Object.entries(typographyFields(state.typography)).forEach(([field, value]) => {
    if (value !== null) form.append(field, String(value));
  });
}

/** File index → stamp id → its pages, and its position when one was dragged. */
export type DeliveryPlacements = Record<number, Record<number, Partial<StampPosition>>>;

/** File index → what that file carries. */
export type DeliveryCertifications = Record<number, FileCertificationData>;

/**
 * The step between choosing files and handing them over.
 *
 * Since 2026-11-14 it is where the translator says what **each file** carries. A round
 * is a source and a target, and they are certified differently: «السورس بيتختم بس
 * بالختم بدون ليترهيد», the target takes the letterhead and the seal, or the letterhead
 * alone. So the translator picks a file, chooses letterhead / seal / both and the pages
 * each goes on, places each seal where it fits — they are the only one who has read the
 * document and can see where the blank space is — then moves to the next file.
 *
 * Each file opens on a sensible choice (a file named like a source gets its seal
 * alone), so a translator who changes nothing still delivers. Whatever is chosen here
 * reaches the PM pre-filled at approval, where it can still be changed.
 */
export function DeliverDialog({
  open,
  files,
  onCancel,
  onConfirm,
  submitting,
  title = "تسليم الترجمة",
  description,
  confirmLabel = "تسليم",
}: {
  open: boolean;
  files: File[];
  onCancel: () => void;
  onConfirm: (placements: DeliveryPlacements, certifications: DeliveryCertifications) => void;
  submitting: boolean;
  /** Reused to correct a delivery awaiting review, where "deliver" is the wrong word. */
  title?: string;
  description?: string;
  confirmLabel?: string;
}) {
  const [states, setStates] = useState<Record<string, FileCertificationState>>({});
  const [seeded, setSeeded] = useState(false);

  const { data, isLoading } = useQuery({
    queryKey: ["portal-templates"],
    queryFn: () => api<{ data: LetterheadTemplate[] }>("/portal/templates").then((r) => r.data),
    enabled: open,
  });

  const letterheads = useMemo(() => data?.filter((t) => t.kind === "letterhead") ?? [], [data]);
  const stamps = useMemo(() => data?.filter((t) => t.kind === "stamp") ?? [], [data]);

  const certifiable: CertifiableFile[] = files.map((file, index) => ({
    key: String(index),
    name: file.name,
  }));

  // Seeded once the templates are in, during render — the parent remounts per staging.
  if (!seeded && data) {
    setSeeded(true);
    setStates(
      Object.fromEntries(
        files.map((file, index) => [
          String(index),
          defaultCertification(file.name, letterheads, stamps),
        ]),
      ),
    );
  }

  function loadSurface(file: CertifiableFile, state: FileCertificationState) {
    return async (pages: string): Promise<StampSurface> => {
      const form = new FormData();
      form.append("file", files[Number(file.key)]);
      if (state.withLetterhead && state.letterheadId !== null) {
        form.append("letterhead_id", String(state.letterheadId));
        form.append("letterhead_pages", canonicalPages(state.letterheadPages) ?? "all");
      }
      appendTypography(form, state);
      const page = surfacePageFor(pages);
      if (page !== null) form.append("page", String(page));

      const response = await apiForm<{ data: StampSurface }>("/portal/stamp-surface", form);

      return response.data;
    };
  }

  /**
   * The upload rendered with this file's letterhead and seals, where the translator
   * placed them. Watermarked «مسودة» (PortalController::previewMerge): the certified
   * file only exists once the PM approves.
   */
  function renderPreview(file: CertifiableFile, state: FileCertificationState): Promise<string> {
    const form = new FormData();
    form.append("file", files[Number(file.key)]);
    const certification = certificationPayload(state);
    if (certification.letterhead_id !== null) {
      form.append("letterhead_id", String(certification.letterhead_id));
      form.append("letterhead_pages", String(certification.letterhead_pages));
    }
    certification.stamp_ids.forEach((id) => form.append("stamp_ids[]", String(id)));
    appendTypography(form, state);
    const positions = placementsPayload(state);
    if (Object.keys(positions).length > 0) {
      form.append("stamp_placements[0]", JSON.stringify(positions));
    }

    return renderedPdfUrl("/portal/preview", form);
  }

  const firstProblem = certifiable
    .map((file) => ({ file, problem: states[file.key] ? problemOf(states[file.key]) : null }))
    .find((entry) => entry.problem !== null);

  function confirm() {
    const placements: DeliveryPlacements = {};
    const certifications: DeliveryCertifications = {};

    certifiable.forEach((file, index) => {
      const state = states[file.key];
      if (!state) return;
      certifications[index] = certificationPayload(state);
      const positions = placementsPayload(state);
      if (Object.keys(positions).length > 0) placements[index] = positions;
    });

    onConfirm(placements, certifications);
  }

  return (
    <Dialog
      open={open}
      onOpenChange={(isOpen) => {
        if (!isOpen && !submitting) onCancel();
      }}
    >
      <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-4xl">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>
            {description ??
              (files.length === 1
                ? "سيتم تسليم الملف لمدير المشروع وإيقاف عداد الوقت."
                : `سيتم تسليم ${files.length.toLocaleString("ar-EG")} ملفات لمدير المشروع وإيقاف عداد الوقت.`)}{" "}
            حدد لكل ملف ما يحمله: ترويسة وختم، أو ختم فقط (للسورس)، أو ترويسة فقط — والصفحات.
          </DialogDescription>
        </DialogHeader>

        {!seeded ? (
          <Skeleton className="h-64 rounded-lg" />
        ) : (
          <FileCertificationEditor
            files={certifiable}
            value={states}
            onChange={(key, next) => setStates((current) => ({ ...current, [key]: next }))}
            letterheads={letterheads}
            stamps={stamps}
            loading={isLoading}
            disabled={submitting}
            assetPath={portalAssetPath}
            emptyHint={false}
            loadSurface={loadSurface}
            renderPreview={renderPreview}
            previewNote="هذا شكل الملف بالترويسة والأختام كما اخترتها. عليه علامة «مسودة» لأن الملف المعتمد يصدر بعد اعتماد مدير المشروع."
            surfaceKey={(file, state) =>
              [
                "upload",
                file.key,
                files[Number(file.key)]?.name ?? "",
                files[Number(file.key)]?.size ?? 0,
                state.withLetterhead ? state.letterheadId : "none",
                state.withLetterhead ? canonicalPages(state.letterheadPages) : "",
                state.typography.font ?? "",
                state.typography.sizeDelta,
              ].join("-")
            }
          />
        )}

        <p className="text-[12px] text-muted-foreground">
          الترويسة والختم يُطبعان على الملف النهائي عند اعتماد مدير المشروع — اضغط «معاينة» لترى
          شكله الآن. يصل اختيارك لمدير المشروع كما تركته.
        </p>

        <DialogFooter className="items-center gap-2">
          {firstProblem && (
            <p className="me-auto text-[12px] text-amber-700 dark:text-amber-400">
              {firstProblem.file.name}: {firstProblem.problem}
            </p>
          )}
          <Button type="button" variant="outline" onClick={onCancel} disabled={submitting}>
            إلغاء
          </Button>
          <Button onClick={confirm} loading={submitting} disabled={!seeded || !!firstProblem}>
            <Send className="size-4" />
            {confirmLabel}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
