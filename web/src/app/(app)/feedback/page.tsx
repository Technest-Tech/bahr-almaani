"use client";

import { useQuery } from "@tanstack/react-query";
import { useState } from "react";
import type { ColumnDef } from "@tanstack/react-table";
import { Copy, Paperclip, Plus, Search } from "lucide-react";
import { toast } from "sonner";
import { api, getToken } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { formatRelative } from "@/lib/format";
import type { FeedbackReport, FeedbackStatus, FeedbackType, Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";
import { Button } from "@/components/ui/button";
import { DataTable } from "@/components/ui/data-table";
import { Input } from "@/components/ui/input";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { PageHeader } from "@/components/page-header";
import { ToneBadge } from "@/components/tone-badge";
import { FeedbackDetailDialog } from "@/components/feedback/feedback-detail-dialog";
import {
  FEEDBACK_PRIORITIES,
  FEEDBACK_STATUSES,
  FEEDBACK_TYPES,
  OPEN_FEEDBACK_EVENT,
} from "@/components/feedback/labels";

const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000/api/v1";
const ANY = "any";

/** Tabs: the two "still to do" statuses together first, then each one alone. */
const TABS: { key: string; label: string; statuses: FeedbackStatus[] | null }[] = [
  { key: "active", label: "المفتوحة", statuses: ["open", "in_progress"] },
  { key: "open", label: FEEDBACK_STATUSES.open.label, statuses: ["open"] },
  { key: "in_progress", label: FEEDBACK_STATUSES.in_progress.label, statuses: ["in_progress"] },
  { key: "resolved", label: FEEDBACK_STATUSES.resolved.label, statuses: ["resolved"] },
  { key: "dismissed", label: FEEDBACK_STATUSES.dismissed.label, statuses: ["dismissed"] },
  { key: "all", label: "الكل", statuses: null },
];

type ListResponse = Paginated<FeedbackReport> & { counts: Partial<Record<FeedbackStatus, number>> };

/**
 * What the team reported from the floating button. Everyone sees their own and
 * the answer to it; whoever holds feedback.manage sees everyone's and triages.
 */
export default function FeedbackPage() {
  const { can } = useAuth();
  const manage = can("feedback.manage");

  const [tab, setTab] = useState("active");
  const [type, setType] = useState(ANY);
  const [q, setQ] = useState("");
  const [page, setPage] = useState(1);
  // `?open=12` — where the bell notification lands. The staff layout renders
  // nothing until the session loads, so this never runs on the server.
  const [openId, setOpenId] = useState<number | null>(() =>
    typeof window === "undefined"
      ? null
      : Number(new URLSearchParams(window.location.search).get("open")) || null,
  );

  const statuses = TABS.find((t) => t.key === tab)?.statuses ?? null;
  const params = new URLSearchParams({ page: String(page) });
  if (statuses) params.set("status", statuses.join(","));
  if (type !== ANY) params.set("type", type);
  if (q) params.set("q", q);

  const { data, isLoading } = useQuery({
    queryKey: ["feedback", "list", tab, type, q, page],
    queryFn: () => api<ListResponse>(`/feedback?${params.toString()}`),
  });

  const counts = data?.counts ?? {};
  const countFor = (list: FeedbackStatus[] | null) =>
    (list ?? (Object.keys(FEEDBACK_STATUSES) as FeedbackStatus[])).reduce(
      (sum, status) => sum + (counts[status] ?? 0),
      0,
    );

  async function copyOpen() {
    try {
      const response = await fetch(`${API_URL}/feedback/export?status=open,in_progress`, {
        headers: { Authorization: `Bearer ${getToken()}`, Accept: "text/markdown" },
      });
      if (!response.ok) throw new Error();
      const text = await response.text();
      if (!text.trim()) {
        toast.info("لا توجد بلاغات مفتوحة");
        return;
      }
      await navigator.clipboard.writeText(text);
      toast.success("نُسخت البلاغات المفتوحة بصيغة Markdown");
    } catch {
      toast.error("تعذر النسخ");
    }
  }

  const columns: ColumnDef<FeedbackReport, unknown>[] = [
    {
      accessorKey: "id",
      enableHiding: false,
      header: "#",
      cell: ({ row }) => <span className="text-xs text-muted-foreground tabular-nums">{row.original.id}</span>,
    },
    {
      accessorKey: "title",
      enableHiding: false,
      header: "العنوان",
      cell: ({ row }) => {
        const report = row.original;
        const meta = FEEDBACK_TYPES[report.type];
        return (
          <div className="flex min-w-0 items-center gap-2">
            <meta.icon className="size-4 shrink-0 text-muted-foreground" />
            <span className="line-clamp-1 font-medium">{report.title}</span>
            {report.attachments.length > 0 && (
              <span className="flex shrink-0 items-center gap-0.5 text-xs text-muted-foreground">
                <Paperclip className="size-3" />
                {report.attachments.length}
              </span>
            )}
          </div>
        );
      },
    },
    {
      accessorKey: "type",
      meta: { label: "النوع" },
      header: "النوع",
      cell: ({ row }) => {
        const meta = FEEDBACK_TYPES[row.original.type];
        return <ToneBadge tone={meta.tone}>{meta.label}</ToneBadge>;
      },
    },
    {
      accessorKey: "priority",
      meta: { label: "الأولوية" },
      header: "الأولوية",
      cell: ({ row }) => {
        const meta = FEEDBACK_PRIORITIES[row.original.priority];
        return <ToneBadge tone={meta.tone}>{meta.label}</ToneBadge>;
      },
    },
    {
      accessorKey: "status",
      meta: { label: "الحالة" },
      header: "الحالة",
      cell: ({ row }) => {
        const meta = FEEDBACK_STATUSES[row.original.status];
        return <ToneBadge tone={meta.tone}>{meta.label}</ToneBadge>;
      },
    },
    ...(manage
      ? ([
          {
            id: "reporter",
            meta: { label: "المُبلِّغ" },
            header: "المُبلِّغ",
            cell: ({ row }) => <span className="text-sm">{row.original.reporter?.name ?? "—"}</span>,
          },
        ] satisfies ColumnDef<FeedbackReport, unknown>[])
      : []),
    {
      accessorKey: "created_at",
      meta: { label: "التاريخ" },
      header: "التاريخ",
      cell: ({ row }) => (
        <span className="text-xs whitespace-nowrap text-muted-foreground">
          {formatRelative(row.original.created_at)}
        </span>
      ),
    },
  ];

  return (
    <div className="w-full space-y-5">
      <PageHeader
        title="البلاغات والاقتراحات"
        description={
          manage
            ? "ما أبلغ عنه الفريق من مشكلات واقتراحات — مع لقطات الشاشة والتفاصيل التقنية التي أرفقها المتصفح تلقائياً."
            : "ما أرسلته من مشكلات واقتراحات وما آلت إليه. أرسل جديداً من الزر العائم أسفل الشاشة."
        }
      >
        {manage && (
          <Button variant="outline" onClick={copyOpen}>
            <Copy className="size-4" />
            نسخ المفتوحة Markdown
          </Button>
        )}
        <Button onClick={() => window.dispatchEvent(new Event(OPEN_FEEDBACK_EVENT))}>
          <Plus className="size-4" />
          بلاغ جديد
        </Button>
      </PageHeader>

      <div className="flex flex-wrap gap-1.5">
        {TABS.map((t) => (
          <button
            key={t.key}
            type="button"
            onClick={() => {
              setTab(t.key);
              setPage(1);
            }}
            className={cn(
              "inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-sm transition-colors",
              tab === t.key ? "border-primary bg-primary text-primary-foreground" : "hover:bg-accent",
            )}
          >
            {t.label}
            <span
              className={cn(
                "rounded-full px-1.5 text-xs tabular-nums",
                tab === t.key ? "bg-primary-foreground/20" : "bg-muted text-muted-foreground",
              )}
            >
              {countFor(t.statuses)}
            </span>
          </button>
        ))}
      </div>

      <DataTable
        columns={columns}
        data={data?.data}
        loading={isLoading}
        meta={data?.meta}
        onPageChange={setPage}
        onRowClick={(report) => setOpenId(report.id)}
        emptyTitle="لا توجد بلاغات هنا"
        emptyDescription="استخدم الزر العائم أسفل أي صفحة للإبلاغ عن مشكلة أو اقتراح ميزة."
        totalLabel={(total) => `${total} بلاغ`}
        toolbar={
          <div className="flex flex-wrap items-center gap-2">
            <div className="relative min-w-48 flex-1">
              <Search className="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
              <Input
                value={q}
                onChange={(event) => {
                  setQ(event.target.value);
                  setPage(1);
                }}
                placeholder="ابحث في العنوان والوصف…"
                className="ps-8"
              />
            </div>
            <Select
              value={type}
              onValueChange={(value) => {
                setType(value);
                setPage(1);
              }}
            >
              <SelectTrigger className="w-40">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={ANY}>كل الأنواع</SelectItem>
                {(Object.keys(FEEDBACK_TYPES) as FeedbackType[]).map((key) => (
                  <SelectItem key={key} value={key}>
                    {FEEDBACK_TYPES[key].label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        }
      />

      <FeedbackDetailDialog reportId={openId} manage={manage} onClose={() => setOpenId(null)} />
    </div>
  );
}
