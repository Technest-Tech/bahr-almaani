"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useEffect, useState } from "react";
import { Copy, Download, ExternalLink, FileText, Trash2 } from "lucide-react";
import { toast } from "sonner";
import { api, fetchBlob, getToken } from "@/lib/api";
import { formatBytes, officeFormat } from "@/lib/format";
import { useFileTransfer } from "@/lib/use-transfer";
import type { FeedbackAttachment, FeedbackPriority, FeedbackReport, FeedbackStatus } from "@/lib/types";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { Skeleton } from "@/components/ui/skeleton";
import { Textarea } from "@/components/ui/textarea";
import { ToneBadge } from "@/components/tone-badge";
import { useConfirm } from "@/components/confirm";
import { Field } from "@/components/field";
import { FEEDBACK_PRIORITIES, FEEDBACK_STATUSES, FEEDBACK_TYPES } from "./labels";

const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000/api/v1";

const dateTime = officeFormat({ dateStyle: "medium", timeStyle: "short" });

/** An image attachment, fetched with the bearer token — `<img src>` cannot carry one. */
function ImageAttachment({ reportId, file }: { reportId: number; file: FeedbackAttachment }) {
  const [url, setUrl] = useState<string | null>(null);

  useEffect(() => {
    let objectUrl: string | null = null;
    let cancelled = false;
    fetchBlob(`/feedback/${reportId}/attachments/${file.index}`)
      .then((blob) => {
        if (cancelled) return;
        objectUrl = URL.createObjectURL(blob);
        setUrl(objectUrl);
      })
      .catch(() => undefined);
    return () => {
      cancelled = true;
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  }, [reportId, file.index]);

  if (!url) return <Skeleton className="aspect-video w-full rounded-md" />;

  return (
    <a href={url} target="_blank" rel="noreferrer" className="block overflow-hidden rounded-md border">
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <img src={url} alt={file.name} className="w-full object-contain" />
    </a>
  );
}

function Section({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <section className="space-y-1.5">
      <h3 className="text-xs font-semibold text-muted-foreground">{title}</h3>
      {children}
    </section>
  );
}

/** One report in full — and, for whoever triages, its status, note and export. */
export function FeedbackDetailDialog({
  reportId,
  manage,
  onClose,
}: {
  reportId: number | null;
  manage: boolean;
  onClose: () => void;
}) {
  const queryClient = useQueryClient();
  const { confirm } = useConfirm();
  const { download } = useFileTransfer();
  // The draft note belongs to one report; opening another starts clean.
  const [draft, setDraft] = useState<{ id: number | null; text: string } | null>(null);
  const note = draft && draft.id === reportId ? draft.text : null;
  const setNote = (text: string) => setDraft({ id: reportId, text });

  const { data, isLoading } = useQuery({
    queryKey: ["feedback", "one", reportId],
    queryFn: () => api<{ data: FeedbackReport }>(`/feedback/${reportId}`),
    enabled: reportId !== null,
  });
  const report = data?.data;

  const update = useMutation({
    mutationFn: (payload: Partial<Pick<FeedbackReport, "status" | "priority" | "admin_note">>) =>
      api(`/feedback/${reportId}`, { method: "PATCH", json: payload }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["feedback"] });
      toast.success("تم الحفظ");
    },
    onError: (error) => toast.error(error instanceof Error ? error.message : "حدث خطأ"),
  });

  const remove = useMutation({
    mutationFn: () => api(`/feedback/${reportId}`, { method: "DELETE" }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["feedback"] });
      toast.success("حُذف البلاغ");
      onClose();
    },
    onError: (error) => toast.error(error instanceof Error ? error.message : "حدث خطأ"),
  });

  async function copyMarkdown() {
    try {
      const response = await fetch(`${API_URL}/feedback/export?ids=${reportId}`, {
        headers: { Authorization: `Bearer ${getToken()}`, Accept: "text/markdown" },
      });
      if (!response.ok) throw new Error();
      await navigator.clipboard.writeText(await response.text());
      toast.success("نُسخ البلاغ بصيغة Markdown");
    } catch {
      toast.error("تعذر النسخ");
    }
  }

  const type = report ? FEEDBACK_TYPES[report.type] : null;
  const context = report?.context ?? {};

  return (
    <Dialog open={reportId !== null} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-3xl">
        {isLoading || !report || !type ? (
          <div className="space-y-3">
            <DialogTitle className="sr-only">تحميل البلاغ</DialogTitle>
            <Skeleton className="h-6 w-2/3" />
            <Skeleton className="h-24 w-full" />
          </div>
        ) : (
          <>
            <DialogHeader>
              <div className="flex flex-wrap items-center gap-2">
                <span className="text-xs text-muted-foreground tabular-nums">#{report.id}</span>
                <ToneBadge tone={type.tone}>
                  <type.icon />
                  {type.label}
                </ToneBadge>
                <ToneBadge tone={FEEDBACK_PRIORITIES[report.priority].tone}>
                  {FEEDBACK_PRIORITIES[report.priority].label}
                </ToneBadge>
                <ToneBadge tone={FEEDBACK_STATUSES[report.status].tone}>
                  {FEEDBACK_STATUSES[report.status].label}
                </ToneBadge>
              </div>
              <DialogTitle className="text-lg">{report.title}</DialogTitle>
              <DialogDescription>
                {report.reporter?.name ?? "مستخدم محذوف"} · {dateTime.format(new Date(report.created_at))}
                {report.resolved_at &&
                  ` · أُغلق ${dateTime.format(new Date(report.resolved_at))}${report.resolver ? ` بواسطة ${report.resolver.name}` : ""}`}
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-5">
              <Section title="الوصف">
                <p className="text-sm leading-relaxed whitespace-pre-wrap">{report.description}</p>
              </Section>

              {report.steps && (
                <Section title="خطوات تكرار المشكلة">
                  <p className="text-sm leading-relaxed whitespace-pre-wrap">{report.steps}</p>
                </Section>
              )}

              {report.expected && (
                <Section title="المتوقع">
                  <p className="text-sm leading-relaxed whitespace-pre-wrap">{report.expected}</p>
                </Section>
              )}

              {report.page_url && (
                <Section title="الصفحة">
                  <a
                    href={report.page_url}
                    target="_blank"
                    rel="noreferrer"
                    dir="ltr"
                    className="inline-flex items-center gap-1 text-sm break-all text-primary hover:underline"
                  >
                    {report.page_url}
                    <ExternalLink className="size-3 shrink-0" />
                  </a>
                </Section>
              )}

              {report.attachments.length > 0 && (
                <Section title={`المرفقات (${report.attachments.length})`}>
                  <div className="grid gap-3 sm:grid-cols-2">
                    {report.attachments.map((file) =>
                      file.is_image ? (
                        <ImageAttachment key={file.index} reportId={report.id} file={file} />
                      ) : (
                        <button
                          key={file.index}
                          type="button"
                          onClick={() =>
                            download(`/feedback/${report.id}/attachments/${file.index}?download=1`, file.name).catch(
                              () => toast.error("تعذر التحميل"),
                            )
                          }
                          className="flex items-center gap-3 self-start rounded-md border p-3 text-start hover:bg-accent"
                        >
                          <FileText className="size-5 shrink-0 text-muted-foreground" />
                          <span className="min-w-0 flex-1">
                            <span className="block truncate text-sm">{file.name}</span>
                            <span className="text-xs text-muted-foreground">{formatBytes(file.size)}</span>
                          </span>
                          <Download className="size-4 text-muted-foreground" />
                        </button>
                      ),
                    )}
                  </div>
                </Section>
              )}

              {(context.errors?.length || context.requests?.length) && (
                <Section title="ما سجّله المتصفح قبل البلاغ">
                  <pre
                    dir="ltr"
                    className="max-h-56 overflow-auto rounded-md bg-muted p-3 text-start font-mono text-[11px] whitespace-pre-wrap"
                  >
                    {[
                      ...(context.requests ?? []).map(
                        (r) => `${r.at.slice(11, 19)}  ${r.method} ${r.path} → ${r.status}  ${r.message}`,
                      ),
                      ...(context.errors ?? []).map((e) => `${e.at.slice(11, 19)}  ${e.message}`),
                    ].join("\n")}
                  </pre>
                </Section>
              )}

              <details className="rounded-md border text-xs">
                <summary className="cursor-pointer px-3 py-2 text-muted-foreground">
                  التفاصيل التقنية الكاملة
                </summary>
                <pre
                  dir="ltr"
                  className="max-h-72 overflow-auto border-t p-3 text-start font-mono text-[11px] whitespace-pre-wrap"
                >
                  {JSON.stringify(context, null, 2)}
                </pre>
              </details>

              {!manage && report.admin_note && (
                <Section title="رد الإدارة">
                  <p className="rounded-md bg-muted p-3 text-sm whitespace-pre-wrap">{report.admin_note}</p>
                </Section>
              )}

              {manage && (
                <div className="space-y-4 rounded-lg border bg-muted/30 p-4">
                  <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="الحالة" htmlFor="fb-status">
                      <Select
                        value={report.status}
                        onValueChange={(status) => update.mutate({ status: status as FeedbackStatus })}
                      >
                        <SelectTrigger id="fb-status" className="w-full">
                          <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                          {(Object.keys(FEEDBACK_STATUSES) as FeedbackStatus[]).map((status) => (
                            <SelectItem key={status} value={status}>
                              {FEEDBACK_STATUSES[status].label}
                            </SelectItem>
                          ))}
                        </SelectContent>
                      </Select>
                    </Field>
                    <Field label="الأولوية" htmlFor="fb-priority-edit">
                      <Select
                        value={report.priority}
                        onValueChange={(priority) => update.mutate({ priority: priority as FeedbackPriority })}
                      >
                        <SelectTrigger id="fb-priority-edit" className="w-full">
                          <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                          {(Object.keys(FEEDBACK_PRIORITIES) as FeedbackPriority[]).map((priority) => (
                            <SelectItem key={priority} value={priority}>
                              {FEEDBACK_PRIORITIES[priority].label}
                            </SelectItem>
                          ))}
                        </SelectContent>
                      </Select>
                    </Field>
                  </div>
                  <Field
                    label="ملاحظة للمُبلِّغ"
                    htmlFor="fb-note"
                    hint="يراها صاحب البلاغ في صفحة بلاغاته."
                  >
                    <Textarea
                      id="fb-note"
                      rows={2}
                      value={note ?? report.admin_note ?? ""}
                      onChange={(event) => setNote(event.target.value)}
                      maxLength={5000}
                    />
                  </Field>
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap gap-2">
                      <Button
                        size="sm"
                        disabled={note === null || update.isPending}
                        onClick={() => update.mutate({ admin_note: note || null })}
                      >
                        حفظ الملاحظة
                      </Button>
                      <Button size="sm" variant="outline" onClick={copyMarkdown}>
                        <Copy className="size-4" />
                        نسخ Markdown
                      </Button>
                    </div>
                    <Button
                      size="sm"
                      variant="ghost"
                      className="text-destructive hover:text-destructive"
                      onClick={async () => {
                        if (
                          await confirm({
                            title: `حذف البلاغ #${report.id}؟`,
                            description: "يُحذف البلاغ ومرفقاته نهائياً. لإغلاقه مع الإبقاء عليه، غيّر حالته.",
                            confirmLabel: "حذف",
                            destructive: true,
                          })
                        )
                          remove.mutate();
                      }}
                    >
                      <Trash2 className="size-4" />
                      حذف
                    </Button>
                  </div>
                </div>
              )}
            </div>
          </>
        )}
      </DialogContent>
    </Dialog>
  );
}
