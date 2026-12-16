"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useRef } from "react";
import { CaseSensitive, Loader2, Trash2, Upload } from "lucide-react";
import { toast } from "sonner";
import { api, apiForm } from "@/lib/api";
import type { DocumentFont } from "@/lib/types";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { ToneBadge } from "@/components/tone-badge";
import { useConfirm } from "@/components/confirm";

const styleOf = (font: DocumentFont) =>
  font.bold && font.italic ? "عريض مائل" : font.bold ? "عريض" : font.italic ? "مائل" : "عادي";

/**
 * The office's own fonts (asked 2026-12-16). A document is drawn with the file uploaded
 * here whenever it names that font, so the Windows Calibri ends the borrowed Arabic.
 *
 * Says what nobody could tell otherwise: whether the file carries Arabic at all, whether
 * the bold one is missing (bold Arabic is then drawn in Arial, see 59-office-fallback.conf),
 * and that a name already in the preview's list was updated rather than added — the office
 * uploaded Calibri, saw no new name and took it for a failed upload (2026-12-16).
 */
export function FontsSection() {
  const { confirm } = useConfirm();
  const queryClient = useQueryClient();
  const input = useRef<HTMLInputElement>(null);

  const { data, isLoading } = useQuery({
    queryKey: ["fonts"],
    queryFn: () => api<{ data: DocumentFont[] }>("/fonts").then((r) => r.data),
    // The converter takes a few seconds to pick a new font up.
    refetchInterval: (query) =>
      query.state.data?.some((font) => font.status === "pending") ? 3000 : false,
  });

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ["fonts"] });
    queryClient.invalidateQueries({ queryKey: ["document-fonts"] });
  };

  const upload = useMutation({
    mutationFn: (files: File[]) => {
      const form = new FormData();
      files.forEach((file) => form.append("files[]", file));

      return apiForm<{ data: DocumentFont[]; rejected: string[] }>("/fonts", form);
    },
    onSuccess: ({ data: uploaded, rejected }) => {
      invalidate();
      const updated = [...new Set(uploaded.filter((f) => f.replaces_installed).map((f) => f.family))];
      toast.success(
        "تم رفع الخطوط — جارٍ تجهيزها للاستخدام",
        updated.length > 0
          ? { description: `تم تحديث ${updated.join("، ")} الموجود في القائمة، فلن يظهر اسم جديد.` }
          : undefined,
      );
      if (rejected.length > 0) toast.error(`ملفات ليست خطوطاً صالحة: ${rejected.join("، ")}`);
    },
    onError: (err) => toast.error(err instanceof Error ? err.message : "تعذر رفع الخطوط"),
  });

  const remove = useMutation({
    mutationFn: (font: DocumentFont) => api(`/fonts/${font.id}`, { method: "DELETE" }),
    onSuccess: () => {
      invalidate();
      toast.success("تم حذف الخط");
    },
    onError: (err) => toast.error(err instanceof Error ? err.message : "حدث خطأ"),
  });

  async function confirmRemove(font: DocumentFont) {
    if (
      await confirm({
        title: `حذف «${font.family}» (${styleOf(font)})؟`,
        description: "الملفات المكتوبة بهذا الخط ستُرسم بعدها بالخط المثبت على النظام أو بأقرب بديل له.",
        confirmLabel: "حذف",
        destructive: true,
      })
    )
      remove.mutate(font);
  }

  const families = new Map<string, DocumentFont[]>();
  data?.forEach((font) => families.set(font.family, [...(families.get(font.family) ?? []), font]));

  return (
    <section className="space-y-3">
      <div className="flex flex-wrap items-center gap-2">
        <h2 className="flex items-center gap-2 text-sm font-semibold">
          <CaseSensitive className="size-4" />
          الخطوط
        </h2>
        <span className="text-xs text-muted-foreground">
          خطوط المكتب التي تُكتب بها ملفات Word، ليخرج الملف المعتمد بالخط نفسه
        </span>
        <Button
          size="sm"
          variant="outline"
          className="ms-auto"
          loading={upload.isPending}
          onClick={() => input.current?.click()}
        >
          <Upload className="size-4" />
          رفع خطوط
        </Button>
        <input
          ref={input}
          type="file"
          multiple
          accept=".ttf,.otf"
          aria-label="ملفات الخطوط"
          className="hidden"
          onChange={(event) => {
            const files = Array.from(event.target.files ?? []);
            event.target.value = "";
            if (files.length > 0) upload.mutate(files);
          }}
        />
      </div>

      <p className="rounded-lg border bg-muted/30 px-3 py-2 text-[12px] text-muted-foreground">
        من جهاز ويندوز: افتح المجلد <bdi dir="ltr">C:\Windows\Fonts</bdi>، انسخ الخط (مثل Calibri) والصقه
        على سطح المكتب، ثم ارفع كل الملفات التي تظهر — العادي والعريض والمائل — مرة واحدة.
      </p>

      {isLoading ? (
        <Skeleton className="h-24 rounded-xl" />
      ) : families.size === 0 ? (
        <div className="rounded-xl border border-dashed bg-card/50 py-8 text-center">
          <p className="text-sm font-medium">لم تُرفع خطوط بعد</p>
        </div>
      ) : (
        <ul className="divide-y rounded-xl border bg-card">
          {[...families].map(([family, fonts]) => {
            const arabic = fonts.some((font) => font.has_arabic);
            const regular = fonts.some((font) => !font.bold && !font.italic);
            // A bold file without Arabic leaves bold Arabic where a missing one does.
            const bold = fonts.some((font) => font.bold && !font.italic && (font.has_arabic || !arabic));
            const updates = fonts.some((font) => font.replaces_installed);

            return (
              <li key={family} className="space-y-2 px-4 py-3">
                <div className="flex flex-wrap items-center gap-2">
                  <bdi className="text-sm font-semibold">{family}</bdi>
                  {arabic ? (
                    <ToneBadge tone="green">عربي وإنجليزي</ToneBadge>
                  ) : (
                    <ToneBadge tone="amber">بدون حروف عربية — العربي سيُرسم بخط آخر</ToneBadge>
                  )}
                  {(!regular || !bold) && (
                    <ToneBadge tone="amber">
                      {!regular ? "الملف العادي غير مرفوع" : "الملف العريض (Bold) غير مرفوع"}
                    </ToneBadge>
                  )}
                </div>
                {updates && (
                  <p className="text-[12px] text-muted-foreground">
                    حدّث هذا الملف خط <bdi>{family}</bdi> الموجود في قائمة المعاينة، فلن يظهر اسم جديد.
                    {arabic && regular && !bold && " العربي العريض يُرسم بخط Arial حتى ترفع الملف العريض."}
                  </p>
                )}
                <ul className="flex flex-wrap gap-2">
                  {fonts.map((font) => (
                    <li
                      key={font.id}
                      title={font.original_name}
                      className="flex items-center gap-1.5 rounded-md border ps-2.5 text-[12px]"
                    >
                      {styleOf(font)}
                      {font.status === "pending" && (
                        <span className="flex items-center gap-1 text-muted-foreground">
                          <Loader2 className="size-3 animate-spin" />
                          جارٍ التجهيز
                        </span>
                      )}
                      {font.status === "ready" && (
                        <span className="text-emerald-700 dark:text-emerald-400">جاهز</span>
                      )}
                      {font.status === "failed" && (
                        <span className="text-destructive">تعذر استخدامه — ارفعه مرة أخرى</span>
                      )}
                      <Button
                        variant="ghost"
                        size="icon-sm"
                        aria-label={`حذف ${family} ${styleOf(font)}`}
                        className="text-muted-foreground hover:text-destructive"
                        disabled={remove.isPending}
                        onClick={() => confirmRemove(font)}
                      >
                        <Trash2 className="size-3.5" />
                      </Button>
                    </li>
                  ))}
                </ul>
              </li>
            );
          })}
        </ul>
      )}
    </section>
  );
}
