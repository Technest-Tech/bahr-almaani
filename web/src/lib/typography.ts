/**
 * The font and size a Word file is certified in — mirrors `App\Support\DocxTypography`.
 *
 * Only fonts installed on the converter are offered: any other name would be silently
 * swapped for a substitute, and the preview would show a font nobody chose.
 */
export const DOCUMENT_FONTS: { value: string; label: string }[] = [
  { value: "Sakkal Majalla", label: "Sakkal Majalla" },
  { value: "Simplified Arabic", label: "Simplified Arabic" },
  { value: "Times New Roman", label: "Times New Roman" },
  { value: "Arial", label: "Arial" },
  { value: "Calibri", label: "Calibri" },
];

export const MIN_SIZE_DELTA = -4;
export const MAX_SIZE_DELTA = 8;

export interface Typography {
  /** null = the fonts the file was written in. */
  font: string | null;
  /** Points added to every size in the file, so headings stay larger than the body. */
  sizeDelta: number;
}

export const OWN_TYPOGRAPHY: Typography = { font: null, sizeDelta: 0 };

export const sameTypography = (a: Typography, b: Typography) =>
  a.font === b.font && a.sizeDelta === b.sizeDelta;

export const isOwnTypography = (value: Typography) => sameTypography(value, OWN_TYPOGRAPHY);

/** A PDF or a scan is already drawn; only a .docx carries text that can be restyled. */
export const canRestyle = (fileName: string) => /\.docx$/i.test(fileName);

export function sizeLabel(delta: number): string {
  if (delta === 0) return "كما هو";
  const points = Math.abs(delta).toLocaleString("ar-EG");

  return delta > 0 ? `أكبر ${points}` : `أصغر ${points}`;
}

/** «Sakkal Majalla، أكبر ٢» — or null when the file keeps its own look. */
export function typographyLabel(value: Typography): string | null {
  if (isOwnTypography(value)) return null;

  return [value.font ?? "خط الملف", value.sizeDelta !== 0 ? sizeLabel(value.sizeDelta) : null]
    .filter(Boolean)
    .join("، ");
}

/** The wire fields, absent when nothing was changed. */
export function typographyFields(value: Typography): { font?: string | null; font_size_delta?: number } {
  return isOwnTypography(value) ? {} : { font: value.font, font_size_delta: value.sizeDelta };
}
