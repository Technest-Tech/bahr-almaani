"use client";

import { CheckCircle2, IdCard, X } from "lucide-react";
import { toast } from "sonner";
import { api } from "@/lib/api";
import { dateTimeFormatter } from "@/lib/format";
import type { DocumentRequest } from "@/lib/types";
import { Button } from "@/components/ui/button";
import { ToneBadge } from "@/components/tone-badge";
import { useConfirm } from "@/components/confirm";

/**
 * What has been asked for on the file the translator holds — by them or by the
 * office — and whether it has arrived. The document itself lands in the project's
 * file list above; this says which one answers what.
 */
export function DocumentRequestsList({
  requests,
  onChanged,
}: {
  requests: DocumentRequest[];
  onChanged: () => void;
}) {
  const { confirm } = useConfirm();

  if (requests.length === 0) return null;

  async function withdraw(request: DocumentRequest) {
    if (
      !(await confirm({
        title: `سحب طلب «${request.kind_label}»؟`,
        description: "لن يظل الطلب مفتوحاً عند من رفع الملف.",
        confirmLabel: "سحب الطلب",
        destructive: true,
      }))
    )
      return;

    try {
      await api(`/portal/document-requests/${request.id}`, { method: "DELETE" });
      toast.success("سُحب الطلب");
      onChanged();
    } catch (err) {
      toast.error(err instanceof Error ? err.message : "حدث خطأ");
    }
  }

  return (
    <div>
      <p className="mb-2 flex items-center gap-1.5 text-xs font-medium text-muted-foreground">
        <IdCard className="size-3.5" />
        مستندات مطلوبة
      </p>
      <ul className="space-y-2">
        {requests.map((request) => (
          <li
            key={request.id}
            className="flex flex-wrap items-start justify-between gap-2 rounded-lg border bg-muted/30 px-3 py-2"
          >
            <div className="min-w-0">
              <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                {request.kind_label}
                {request.status === "pending" ? (
                  <ToneBadge tone="amber">
                    {request.addressed_to === "client" ? "بانتظار العميل" : "بانتظار الإدارة"}
                  </ToneBadge>
                ) : (
                  <ToneBadge tone="green">
                    <CheckCircle2 />
                    وصل — تجده في ملفات المشروع
                  </ToneBadge>
                )}
                {!request.mine && <ToneBadge tone="slate">طلب من الإدارة</ToneBadge>}
              </p>
              <p dir="ltr" className="mt-0.5 truncate text-start text-xs text-muted-foreground">
                {request.file_name ?? <span dir="rtl">المشروع ككل</span>}
              </p>
              {request.note && (
                <p className="mt-1 whitespace-pre-wrap text-xs text-muted-foreground">{request.note}</p>
              )}
              <p className="mt-1 text-[11px] text-muted-foreground/80">
                {dateTimeFormatter.format(new Date(request.created_at))}
              </p>
            </div>
            {request.mine && request.status === "pending" && (
              <Button size="sm" variant="ghost" onClick={() => withdraw(request)}>
                <X className="size-3.5" />
                سحب
              </Button>
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}
