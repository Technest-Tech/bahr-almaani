import type { CSSProperties } from "react";
import type { PageSpec, Placement, StampPosition } from "@/lib/types";

/** A4 portrait — the sheet the placement preview draws. */
export const A4_MM = { width: 210, height: 297 };

const percentX = (mm: number) => `${(mm / A4_MM.width) * 100}%`;
const percentY = (mm: number) => `${(mm / A4_MM.height) * 100}%`;

/**
 * CSS placement of the asset on a page-shaped preview box (must be `dir="ltr"`:
 * this is physical paper geometry). Same semantics as
 * `App\Support\PlacementConfig::resolveRect()` — offsets grow from the anchored
 * edge, and shift right/down on a centre anchor. Height stays automatic so the
 * asset keeps its aspect ratio, exactly as `width_mm` implies in the merge.
 */
export function placementStyle(placement: Placement): CSSProperties {
  const [vertical, horizontal] = placement.anchor.split("-");
  const offsetX = percentX(placement.offset_x_mm);
  const offsetY = percentY(placement.offset_y_mm);
  const transforms: string[] = [];

  const style: CSSProperties = {
    position: "absolute",
    width: percentX(placement.width_mm ?? A4_MM.width),
    height: "auto",
    opacity: placement.opacity,
  };

  // A null width_mm is "full bleed", and the merge resolves it by fitting the artwork
  // inside the page, not to its width (PlacementConfig::containedWidth). max-height
  // reproduces that here: the browser re-derives the used width from the constrained
  // height, so a taller-than-A4 asset letterboxes in the preview exactly as it does
  // in the export instead of running off the bottom of the sheet.
  if (placement.width_mm === null) style.maxHeight = "100%";

  if (horizontal === "left") style.left = offsetX;
  else if (horizontal === "right") style.right = offsetX;
  else {
    style.left = `calc(50% + ${offsetX})`;
    transforms.push("translateX(-50%)");
  }

  if (vertical === "top") style.top = offsetY;
  else if (vertical === "bottom") style.bottom = offsetY;
  else {
    style.top = `calc(50% + ${offsetY})`;
    transforms.push("translateY(-50%)");
  }

  if (transforms.length) style.transform = transforms.join(" ");

  return style;
}

/**
 * The band the translated text is laid out in, as CSS on the same preview box.
 *
 * This is what a Word deliverable gets: its page margins are widened before
 * conversion (App\Support\DocxPageMargins), so the text reflows into the band at
 * full size and full width. Returns null when the letterhead reserves no band, i.e.
 * the merge is a plain overlay.
 */
export function contentBandStyle(placement: Placement): CSSProperties | null {
  const band = bandMm(placement);

  if (!band) return null;

  return {
    position: "absolute",
    left: 0,
    right: 0,
    top: percentY(band.top),
    height: percentY(band.available),
  };
}

/**
 * The smaller rectangle a deliverable that CANNOT be reflowed is shrunk into — a PDF
 * the translator hands over ready-made, or a scan.
 *
 * Mirrors `PlacementConfig::resolveContentRect()` — change both together. Drawn
 * alongside `contentBandStyle` so the admin can see what the two paths cost before
 * committing a band: the scale is uniform, so the page loses width as well as
 * height, and a 33/27mm band on A4 leaves a 21mm blank gutter down each side.
 */
export function contentShrinkStyle(placement: Placement): CSSProperties | null {
  const band = bandMm(placement);

  if (!band) return null;

  const width = A4_MM.width * (band.available / A4_MM.height);

  return {
    position: "absolute",
    left: percentX((A4_MM.width - width) / 2),
    width: percentX(width),
    top: percentY(band.top),
    height: percentY(band.available),
  };
}

/** Shared band arithmetic; null when nothing is reserved or the band leaves no room. */
function bandMm(placement: Placement): { top: number; available: number } | null {
  const top = placement.content_top_mm ?? 0;
  const bottom = placement.content_bottom_mm ?? 0;

  if (top <= 0 && bottom <= 0) return null;

  const available = A4_MM.height - top - bottom;

  return available > 0 ? { top, available } : null;
}

/**
 * Where a seal lands on a real page, in millimetres from its top-left corner.
 *
 * The rectangle `PlacementConfig::resolveRect()` computes, with the document's own
 * position laid over the seal's template placement exactly as the merge does — change
 * them together. Used to show the other seals on a document while one is being dragged,
 * so two seals are not placed on top of each other.
 *
 * @param ratio the seal's height ÷ width, known once its image has loaded
 */
export function sealRectMm(
  template: Placement,
  position: StampPosition | null | undefined,
  page: { width_mm: number; height_mm: number },
  ratio: number,
): { x: number; y: number; width: number; height: number } {
  const placement = { ...template, ...position };
  // A null width is "full bleed", fitted inside the page — PlacementConfig::containedWidth.
  const width =
    placement.width_mm ??
    (ratio > 0 ? Math.min(page.width_mm, page.height_mm / ratio) : page.width_mm);
  const height = width * ratio;
  const [vertical, horizontal] = placement.anchor.split("-");

  return {
    x:
      horizontal === "left"
        ? placement.offset_x_mm
        : horizontal === "right"
          ? page.width_mm - width - placement.offset_x_mm
          : (page.width_mm - width) / 2 + placement.offset_x_mm,
    y:
      vertical === "top"
        ? placement.offset_y_mm
        : vertical === "bottom"
          ? page.height_mm - height - placement.offset_y_mm
          : (page.height_mm - height) / 2 + placement.offset_y_mm,
    width,
    height,
  };
}

/** Whether a seal set to `pages` is drawn on `page` of `pageCount` — the merge's rule. */
export function sealOnPage(pages: PageSpec, page: number, pageCount: number): boolean {
  if (pages === "all") return true;
  if (pages === "first") return page === 1;
  if (pages === "last") return page === pageCount;

  return pageList(pages)?.includes(page) ?? false;
}

/** The highest page a page list may name — `PlacementConfig::MAX_PAGE`. */
const MAX_PAGE = 999;

const DIGITS: Record<string, string> = {
  "٠": "0", "١": "1", "٢": "2", "٣": "3", "٤": "4", "٥": "5", "٦": "6", "٧": "7", "٨": "8", "٩": "9",
  "۰": "0", "۱": "1", "۲": "2", "۳": "3", "۴": "4", "۵": "5", "۶": "6", "۷": "7", "۸": "8", "۹": "9",
  "،": ",", "–": "-", "—": "-",
};

/**
 * "1-3, 5" → [1, 2, 3, 5]; null when it is not a page list. Mirrors
 * `PlacementConfig::pageList()` — Arabic-Indic digits and the Arabic comma included,
 * because an Arabic keyboard types «١-٣، ٥».
 */
export function pageList(value: string): number[] | null {
  const ascii = value.replace(/[٠-٩۰-۹،–—]/g, (char) => DIGITS[char] ?? char);

  if (!/^\s*\d+(\s*-\s*\d+)?(\s*,\s*\d+(\s*-\s*\d+)?)*\s*,?\s*$/.test(ascii)) return null;

  const pages = new Set<number>();

  for (const part of ascii.split(",").map((piece) => piece.trim()).filter(Boolean)) {
    const bounds = part.split("-").map((bound) => Number.parseInt(bound.trim(), 10));
    const from = Math.min(...bounds);
    const to = Math.max(...bounds);

    if (from < 1 || to > MAX_PAGE) return null;
    for (let page = from; page <= to; page++) pages.add(page);
  }

  return pages.size > 0 ? [...pages].sort((a, b) => a - b) : null;
}

/** The one stored spelling of a page choice ("1-3,5"), or null when it names no pages. */
export function canonicalPages(value: string): PageSpec | null {
  const trimmed = value.trim();
  if (trimmed === "all" || trimmed === "first" || trimmed === "last") return trimmed;

  const pages = pageList(trimmed);
  if (!pages) return null;

  const runs: string[] = [];
  let start = pages[0];
  let previous = pages[0];

  for (const page of [...pages.slice(1), null]) {
    if (page !== null && page === previous + 1) {
      previous = page;
      continue;
    }
    runs.push(start === previous ? String(start) : `${start}-${previous}`);
    if (page !== null) start = previous = page;
  }

  return runs.join(",");
}

/** The page worth showing while placing on `pages`: null = the last (the API's default). */
export function surfacePageFor(pages: PageSpec): number | null {
  if (pages === "last") return null;
  if (pages === "all" || pages === "first") return 1;

  return pageList(pages)?.[0] ?? 1;
}

/** How a page choice reads to a person: «كل الصفحات», «الصفحات 1-3، 5». */
export function pagesLabel(pages: PageSpec): string {
  if (pages === "all") return "كل الصفحات";
  if (pages === "first") return "الصفحة الأولى";
  if (pages === "last") return "الصفحة الأخيرة";

  const list = pageList(pages);

  return list && list.length === 1
    ? `الصفحة ${list[0].toLocaleString("ar-EG")}`
    : `الصفحات ${pages.replace(/,/g, "، ")}`;
}
