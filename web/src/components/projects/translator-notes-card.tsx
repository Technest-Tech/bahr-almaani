"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { CheckCheck, Clock, MessageSquarePlus, Send } from "lucide-react";
import { toast } from "sonner";
import { api, ApiError } from "@/lib/api";
import { dateTimeFormatter } from "@/lib/format";
import type { ProjectNote, ProjectStatus } from "@/lib/types";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Textarea } from "@/components/ui/textarea";

const MAX = 2000;

/** While a translator holds the file — claimed, or sent back for a revision. */
const HELD: ProjectStatus[] = ["claimed", "revision_requested"];

/**
 * Notes to the translator working on the file (asked 2026-11-25: «لو حابب يبعت ملحوظة
 * جديدة للمترجم بعد استلام الملف»). The instructions are written before anyone claims
 * the job; this is what the office adds after. Each note reaches the translator's bell
 * and stays on their file card, and shows here as read once they have seen it.
 *
 * Hidden on a project nobody is working on, unless notes were sent earlier — those stay
 * on the record.
 */
export function TranslatorNotesCard({
  projectId,
  status,
  canSend,
}: {
  projectId: number;
  status: ProjectStatus;
  canSend: boolean;
}) {
  const queryClient = useQueryClient();
  const [body, setBody] = useState("");
  const held = HELD.includes(status);

  const { data: notes } = useQuery({
    queryKey: ["project", projectId, "notes"],
    queryFn: () => api<{ data: ProjectNote[] }>(`/projects/${projectId}/notes`).then((r) => r.data),
  });

  const send = useMutation({
    mutationFn: () => api(`/projects/${projectId}/notes`, { method: "POST", json: { body } }),
    onSuccess: () => {
      setBody("");
      toast.success("أُرسلت الملاحظة للمترجم");
      queryClient.invalidateQueries({ queryKey: ["project", projectId, "notes"] });
    },
    onError: (err) =>
      toast.error(
        err instanceof ApiError && err.errors
          ? Object.values(err.errors)[0][0]
          : err instanceof Error
            ? err.message
            : "تعذّر إرسال الملاحظة",
      ),
  });

  if (!held && !notes?.length) return null;

  return (
    <Card className="gap-0 py-0">
      <CardHeader className="border-b py-4!">
        <CardTitle className="flex items-center gap-2 text-sm">
          <MessageSquarePlus className="size-4" />
          ملاحظات للمترجم
        </CardTitle>
      </CardHeader>
      <CardContent className="space-y-3 p-4">
        {held && canSend && (
          <form
            className="space-y-2"
            onSubmit={(event) => {
              event.preventDefault();
              if (body.trim()) send.mutate();
            }}
          >
            <Textarea
              value={body}
              onChange={(event) => setBody(event.target.value)}
              maxLength={MAX}
              rows={3}
              placeholder="ملاحظة جديدة تصل للمترجم فوراً على الملف الذي يعمل عليه"
              aria-label="ملاحظة للمترجم"
            />
            <div className="flex items-center justify-between gap-2">
              <span className="text-[11px] text-muted-foreground">
                {body.length > MAX - 200 ? `${(MAX - body.length).toLocaleString("ar-EG")} حرف متبقٍ` : ""}
              </span>
              <Button type="submit" size="sm" loading={send.isPending} disabled={!body.trim()}>
                <Send className="size-4" />
                إرسال
              </Button>
            </div>
          </form>
        )}

        {notes && notes.length > 0 ? (
          <ul className="space-y-2.5">
            {notes.map((note) => (
              <li key={note.id} className="rounded-lg border bg-muted/30 px-3 py-2">
                <p className="whitespace-pre-wrap text-[13px]">{note.body}</p>
                <p className="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px] text-muted-foreground">
                  <span>
                    {note.author_name ?? "—"} · {dateTimeFormatter.format(new Date(note.created_at))}
                  </span>
                  {note.read_at ? (
                    <span className="inline-flex items-center gap-1 text-emerald-700 dark:text-emerald-400">
                      <CheckCheck className="size-3.5" />
                      قرأها {note.translator_name ?? "المترجم"}
                    </span>
                  ) : (
                    <span className="inline-flex items-center gap-1">
                      <Clock className="size-3.5" />
                      لم تُقرأ بعد
                    </span>
                  )}
                </p>
              </li>
            ))}
          </ul>
        ) : (
          <p className="text-[12px] text-muted-foreground">لم تُرسل ملاحظات بعد.</p>
        )}
      </CardContent>
    </Card>
  );
}
