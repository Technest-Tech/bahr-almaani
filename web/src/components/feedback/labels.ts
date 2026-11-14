import { Bug, CircleHelp, Lightbulb, Sparkles, type LucideIcon } from "lucide-react";
import type { Tone } from "@/components/tone-badge";
import type { FeedbackPriority, FeedbackStatus, FeedbackType } from "@/lib/types";

export const FEEDBACK_TYPES: Record<
  FeedbackType,
  { label: string; hint: string; icon: LucideIcon; tone: Tone }
> = {
  bug: { label: "مشكلة", hint: "شيء لا يعمل كما يجب", icon: Bug, tone: "red" },
  feature: { label: "ميزة جديدة", hint: "شيء غير موجود وتحتاجه", icon: Lightbulb, tone: "violet" },
  improvement: { label: "تحسين", hint: "شيء موجود ويمكن أن يكون أفضل", icon: Sparkles, tone: "blue" },
  question: { label: "استفسار", hint: "لا تعرف كيف تنجز شيئاً", icon: CircleHelp, tone: "slate" },
};

export const FEEDBACK_PRIORITIES: Record<FeedbackPriority, { label: string; tone: Tone }> = {
  low: { label: "منخفضة", tone: "slate" },
  normal: { label: "عادية", tone: "blue" },
  high: { label: "عالية", tone: "amber" },
  critical: { label: "حرجة — توقف العمل", tone: "red" },
};

export const FEEDBACK_STATUSES: Record<FeedbackStatus, { label: string; tone: Tone }> = {
  open: { label: "جديد", tone: "amber" },
  in_progress: { label: "قيد العمل", tone: "blue" },
  resolved: { label: "تم الحل", tone: "green" },
  dismissed: { label: "مغلق دون تنفيذ", tone: "slate" },
};

/** The page's header button opens the same dialog as the floating one. */
export const OPEN_FEEDBACK_EVENT = "bahr:open-feedback";
