"use client";

import { useQueryClient } from "@tanstack/react-query";
import { usePathname } from "next/navigation";
import { useEffect, useRef, useState } from "react";
import { ChevronDown, FileText, ImagePlus, Loader2, MessageSquareWarning, MonitorUp, X } from "lucide-react";
import { toast } from "sonner";
import { apiForm, ApiError } from "@/lib/api";
import {
  collectContext,
  diagnosticsSummary,
  installDiagnostics,
  recordNavigation,
} from "@/lib/diagnostics";
import { formatBytes } from "@/lib/format";
import type { FeedbackPriority, FeedbackType } from "@/lib/types";
import { cn } from "@/lib/utils";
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
import { Textarea } from "@/components/ui/textarea";
import { Field } from "@/components/field";
import { FEEDBACK_PRIORITIES, FEEDBACK_TYPES, OPEN_FEEDBACK_EVENT } from "./labels";

const MAX_FILES = 6;
const MAX_BYTES = 20 * 1024 * 1024;
const ACCEPT = ".png,.jpg,.jpeg,.webp,.gif,.pdf,.doc,.docx,.xls,.xlsx,.txt";

interface Attachment {
  file: File;
  /** Object URL for image thumbnails; null for documents. */
  preview: string | null;
}

const EMPTY = {
  type: "bug" as FeedbackType,
  priority: "normal" as FeedbackPriority,
  title: "",
  description: "",
  steps: "",
  expected: "",
};

const DESCRIPTION_PLACEHOLDER: Record<FeedbackType, string> = {
  bug: "ماذا حدث بالضبط؟ اذكر رقم المشروع أو اسم الملف أو العميل إن وُجد، ونص رسالة الخطأ كما ظهرت.",
  feature: "ما الذي تحتاجه، ولماذا؟ ماذا تفعل اليوم بدلاً منه؟",
  improvement: "ما الذي يعمل الآن، وكيف تريده أن يعمل؟",
  question: "ما الذي تحاول إنجازه؟",
};

/**
 * Grabs one frame of the current tab. The browser asks permission each time;
 * `preferCurrentTab` makes this tab the default choice in Chrome and Edge.
 */
async function captureScreen(): Promise<File | null> {
  const stream = await navigator.mediaDevices.getDisplayMedia({
    video: { displaySurface: "browser" },
    audio: false,
    preferCurrentTab: true,
  } as DisplayMediaStreamOptions);

  try {
    const video = document.createElement("video");
    video.srcObject = stream;
    video.muted = true;
    await video.play();
    // The first frame can still be the permission prompt fading out.
    await new Promise((resolve) => setTimeout(resolve, 400));

    const canvas = document.createElement("canvas");
    canvas.width = video.videoWidth;
    canvas.height = video.videoHeight;
    canvas.getContext("2d")?.drawImage(video, 0, 0);

    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, "image/png"));
    if (!blob) return null;

    const stamp = new Date().toISOString().slice(0, 19).replace(/[:T]/g, "-");
    return new File([blob], `screenshot-${stamp}.png`, { type: "image/png" });
  } finally {
    stream.getTracks().forEach((track) => track.stop());
  }
}

/**
 * The floating button on every staff page: report a problem, suggest a feature,
 * ask a question. What the reporter writes is joined by what the browser knows —
 * the page, the screen size, recent errors and failed requests — so the report
 * can be acted on without a follow-up call.
 */
export function FeedbackButton() {
  const pathname = usePathname();
  const queryClient = useQueryClient();
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState(EMPTY);
  const [attachments, setAttachments] = useState<Attachment[]>([]);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [submitting, setSubmitting] = useState(false);
  const [progress, setProgress] = useState<number | null>(null);
  const [capturing, setCapturing] = useState(false);
  const [dragging, setDragging] = useState(false);
  const [showContext, setShowContext] = useState(false);
  const fileInput = useRef<HTMLInputElement>(null);
  const canCapture =
    typeof navigator !== "undefined" && typeof navigator.mediaDevices?.getDisplayMedia === "function";

  useEffect(() => installDiagnostics(), []);
  useEffect(() => recordNavigation(pathname), [pathname]);

  useEffect(() => {
    const show = () => setOpen(true);
    window.addEventListener(OPEN_FEEDBACK_EVENT, show);
    return () => window.removeEventListener(OPEN_FEEDBACK_EVENT, show);
  }, []);

  // Keyboard: Ctrl/Cmd + Shift + F from anywhere.
  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if ((event.ctrlKey || event.metaKey) && event.shiftKey && event.key.toLowerCase() === "f") {
        event.preventDefault();
        setOpen(true);
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);

  function addFiles(files: Iterable<File>) {
    const incoming: Attachment[] = [];
    for (const file of files) {
      if (file.size > MAX_BYTES) {
        toast.error(`«${file.name}» أكبر من ${formatBytes(MAX_BYTES)}`);
        continue;
      }
      incoming.push({
        file,
        preview: file.type.startsWith("image/") ? URL.createObjectURL(file) : null,
      });
    }

    setAttachments((current) => {
      const room = MAX_FILES - current.length;
      if (incoming.length > room) {
        toast.error(`الحد الأقصى ${MAX_FILES} مرفقات`);
        incoming.slice(room).forEach((item) => item.preview && URL.revokeObjectURL(item.preview));
      }
      return [...current, ...incoming.slice(0, Math.max(room, 0))];
    });
  }

  function removeAttachment(index: number) {
    setAttachments((current) => {
      const item = current[index];
      if (item?.preview) URL.revokeObjectURL(item.preview);
      return current.filter((_, i) => i !== index);
    });
  }

  function reset() {
    attachments.forEach((item) => item.preview && URL.revokeObjectURL(item.preview));
    setAttachments([]);
    setForm(EMPTY);
    setErrors({});
    setShowContext(false);
  }

  async function handleCapture() {
    setCapturing(true);
    setOpen(false);
    // Let the dialog's exit animation finish so it is not in the shot.
    await new Promise((resolve) => setTimeout(resolve, 350));
    try {
      const shot = await captureScreen();
      if (shot) addFiles([shot]);
    } catch (error) {
      if (!(error instanceof DOMException && error.name === "NotAllowedError")) {
        toast.error("تعذر التقاط الشاشة — يمكنك لصق لقطة بـ Ctrl+V بدلاً من ذلك");
      }
    } finally {
      setCapturing(false);
      setOpen(true);
    }
  }

  function handlePaste(event: React.ClipboardEvent) {
    const files = Array.from(event.clipboardData.files);
    if (files.length) {
      event.preventDefault();
      addFiles(files);
    }
  }

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault();
    setSubmitting(true);
    setErrors({});

    const data = new FormData();
    data.set("type", form.type);
    data.set("priority", form.priority);
    data.set("title", form.title);
    data.set("description", form.description);
    if (form.type === "bug") {
      if (form.steps.trim()) data.set("steps", form.steps);
      if (form.expected.trim()) data.set("expected", form.expected);
    }
    data.set("page_url", window.location.href);
    data.set("context", JSON.stringify(collectContext()));
    attachments.forEach((item) => data.append("attachments[]", item.file));

    try {
      await apiForm("/feedback", data, {
        onProgress: (loaded, total) => total && setProgress(Math.round((loaded / total) * 100)),
      });
      toast.success("وصل بلاغك — شكراً، سنتابعه");
      queryClient.invalidateQueries({ queryKey: ["feedback"] });
      reset();
      setOpen(false);
    } catch (error) {
      if (error instanceof ApiError && error.errors) setErrors(error.errors);
      toast.error(error instanceof Error ? error.message : "حدث خطأ");
    } finally {
      setSubmitting(false);
      setProgress(null);
    }
  }

  const summary = open ? diagnosticsSummary() : { errors: 0, requests: 0 };
  const attachmentError = Object.entries(errors).find(([key]) => key.startsWith("attachments"))?.[1]?.[0];

  return (
    <>
      <button
        type="button"
        onClick={() => setOpen(true)}
        title="أبلغ عن مشكلة أو اقترح ميزة (Ctrl+Shift+F)"
        aria-label="أبلغ عن مشكلة أو اقترح ميزة"
        className={cn(
          "group fixed bottom-5 end-5 z-50 flex h-12 items-center gap-2 rounded-full bg-primary ps-3.5 pe-3.5 text-primary-foreground shadow-lg ring-1 ring-black/5 transition-all hover:pe-5 hover:shadow-xl focus-visible:ring-4 focus-visible:ring-ring/40 focus-visible:outline-none print:hidden",
          (open || capturing) && "pointer-events-none opacity-0",
        )}
      >
        <MessageSquareWarning className="size-5 shrink-0" />
        <span className="max-w-0 overflow-hidden text-sm font-medium whitespace-nowrap transition-all duration-200 group-hover:max-w-40 group-focus-visible:max-w-40">
          ملاحظة أو مشكلة؟
        </span>
      </button>

      <Dialog open={open} onOpenChange={(value) => !submitting && setOpen(value)}>
        <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-2xl" onPaste={handlePaste}>
          <DialogHeader>
            <DialogTitle>أبلغ عن مشكلة أو اقترح ميزة</DialogTitle>
            <DialogDescription>
              اكتب ما حدث بكلماتك؛ الصفحة الحالية وتفاصيل المتصفح والأخطاء الأخيرة تُرفق تلقائياً.
            </DialogDescription>
          </DialogHeader>

          <form onSubmit={handleSubmit} className="space-y-4">
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4" role="radiogroup" aria-label="النوع">
              {(Object.keys(FEEDBACK_TYPES) as FeedbackType[]).map((type) => {
                const meta = FEEDBACK_TYPES[type];
                const Icon = meta.icon;
                const active = form.type === type;
                return (
                  <button
                    key={type}
                    type="button"
                    role="radio"
                    aria-checked={active}
                    onClick={() => setForm({ ...form, type })}
                    className={cn(
                      "flex flex-col items-start gap-1 rounded-lg border p-3 text-start transition-colors",
                      active
                        ? "border-primary bg-primary/5 ring-1 ring-primary"
                        : "hover:bg-accent",
                    )}
                  >
                    <Icon className={cn("size-4", active ? "text-primary" : "text-muted-foreground")} />
                    <span className="text-sm font-medium">{meta.label}</span>
                    <span className="text-[11px] leading-tight text-muted-foreground">{meta.hint}</span>
                  </button>
                );
              })}
            </div>

            <div className="grid gap-4 sm:grid-cols-[1fr_12rem]">
              <Field label="العنوان" htmlFor="fb-title" error={errors.title?.[0]}>
                <Input
                  id="fb-title"
                  value={form.title}
                  onChange={(event) => setForm({ ...form, title: event.target.value })}
                  placeholder={
                    form.type === "bug" ? "مثال: عدد الكلمات يظهر صفراً لملف PDF" : "جملة واحدة تلخّص الطلب"
                  }
                  required
                  maxLength={200}
                  autoFocus
                />
              </Field>
              <Field label={form.type === "bug" ? "الخطورة" : "الأولوية"} htmlFor="fb-priority">
                <Select
                  value={form.priority}
                  onValueChange={(value) => setForm({ ...form, priority: value as FeedbackPriority })}
                >
                  <SelectTrigger id="fb-priority" className="w-full">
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

            <Field label="الوصف" htmlFor="fb-description" error={errors.description?.[0]}>
              <Textarea
                id="fb-description"
                rows={4}
                value={form.description}
                onChange={(event) => setForm({ ...form, description: event.target.value })}
                placeholder={DESCRIPTION_PLACEHOLDER[form.type]}
                required
                maxLength={10000}
              />
            </Field>

            {form.type === "bug" && (
              <div className="grid gap-4 sm:grid-cols-2">
                <Field
                  label="خطوات تكرار المشكلة"
                  htmlFor="fb-steps"
                  error={errors.steps?.[0]}
                  hint="اختياري — ماذا فعلت بالترتيب قبل أن تظهر المشكلة؟"
                >
                  <Textarea
                    id="fb-steps"
                    rows={3}
                    value={form.steps}
                    onChange={(event) => setForm({ ...form, steps: event.target.value })}
                    placeholder={"1. فتحت المشروع\n2. رفعت الملف\n3. ..."}
                    maxLength={10000}
                  />
                </Field>
                <Field
                  label="ما الذي كان متوقعاً؟"
                  htmlFor="fb-expected"
                  error={errors.expected?.[0]}
                  hint="اختياري"
                >
                  <Textarea
                    id="fb-expected"
                    rows={3}
                    value={form.expected}
                    onChange={(event) => setForm({ ...form, expected: event.target.value })}
                    maxLength={5000}
                  />
                </Field>
              </div>
            )}

            <div className="space-y-2">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-sm font-medium">
                  صور ومرفقات <span className="font-normal text-muted-foreground">(اختياري)</span>
                </span>
                <div className="flex gap-2">
                  {canCapture && (
                    <Button type="button" variant="outline" size="sm" onClick={handleCapture}>
                      <MonitorUp className="size-4" />
                      التقاط الشاشة
                    </Button>
                  )}
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => fileInput.current?.click()}
                    disabled={attachments.length >= MAX_FILES}
                  >
                    <ImagePlus className="size-4" />
                    إرفاق ملف
                  </Button>
                </div>
              </div>

              <input
                ref={fileInput}
                type="file"
                multiple
                accept={ACCEPT}
                className="hidden"
                onChange={(event) => {
                  if (event.target.files) addFiles(Array.from(event.target.files));
                  event.target.value = "";
                }}
              />

              <div
                onDragOver={(event) => {
                  event.preventDefault();
                  setDragging(true);
                }}
                onDragLeave={() => setDragging(false)}
                onDrop={(event) => {
                  event.preventDefault();
                  setDragging(false);
                  addFiles(Array.from(event.dataTransfer.files));
                }}
                className={cn(
                  "rounded-lg border border-dashed p-3 transition-colors",
                  dragging && "border-primary bg-primary/5",
                )}
              >
                {attachments.length === 0 ? (
                  <p className="py-3 text-center text-xs text-muted-foreground">
                    اسحب الصور هنا، أو الصق لقطة شاشة بـ <kbd className="font-sans">Ctrl+V</kbd>، أو
                    اضغط «التقاط الشاشة». حتى {MAX_FILES} ملفات، {formatBytes(MAX_BYTES)} لكل ملف.
                  </p>
                ) : (
                  <ul className="grid grid-cols-3 gap-2 sm:grid-cols-6">
                    {attachments.map((item, index) => (
                      <li
                        key={`${item.file.name}-${index}`}
                        className="group/att relative aspect-square overflow-hidden rounded-md border bg-muted"
                        title={`${item.file.name} — ${formatBytes(item.file.size)}`}
                      >
                        {item.preview ? (
                          // eslint-disable-next-line @next/next/no-img-element
                          <img src={item.preview} alt={item.file.name} className="size-full object-cover" />
                        ) : (
                          <div className="flex size-full flex-col items-center justify-center gap-1 p-1">
                            <FileText className="size-5 text-muted-foreground" />
                            <span className="line-clamp-2 text-center text-[10px] break-all">
                              {item.file.name}
                            </span>
                          </div>
                        )}
                        <button
                          type="button"
                          onClick={() => removeAttachment(index)}
                          aria-label={`إزالة ${item.file.name}`}
                          className="absolute end-1 top-1 rounded-full bg-black/60 p-0.5 text-white opacity-80 hover:opacity-100"
                        >
                          <X className="size-3" />
                        </button>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
              {attachmentError && <p className="text-xs text-destructive">{attachmentError}</p>}
            </div>

            <div className="rounded-lg bg-muted/50 text-xs text-muted-foreground">
              <button
                type="button"
                onClick={() => setShowContext((value) => !value)}
                className="flex w-full items-center justify-between gap-2 px-3 py-2 text-start"
              >
                <span>
                  يُرفق تلقائياً: الصفحة الحالية، المتصفح وحجم الشاشة
                  {summary.errors > 0 && `، ${summary.errors} خطأ في الصفحة`}
                  {summary.requests > 0 && `، ${summary.requests} طلب فاشل للخادم`}
                </span>
                <ChevronDown className={cn("size-4 shrink-0 transition-transform", showContext && "rotate-180")} />
              </button>
              {showContext && (
                <pre
                  dir="ltr"
                  className="max-h-48 overflow-auto border-t px-3 py-2 text-start font-mono text-[11px] whitespace-pre-wrap"
                >
                  {JSON.stringify(collectContext(), null, 2)}
                </pre>
              )}
            </div>

            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setOpen(false)} disabled={submitting}>
                إلغاء
              </Button>
              <Button type="submit" disabled={submitting}>
                {submitting && <Loader2 className="size-4 animate-spin" />}
                {submitting && progress !== null && attachments.length > 0 ? `جارٍ الإرسال ${progress}%` : "إرسال"}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </>
  );
}
