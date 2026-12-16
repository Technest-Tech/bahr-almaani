<?php

namespace App\Support;

use App\Models\DocumentFont;
use ZipArchive;

/**
 * Sets one font, and steps the text size up or down, across a whole .docx.
 *
 * Asked for 2026-12-16: the preview shows the certified file, and the office wants to
 * fix what it sees there — pick the font and the size, look again, press «تم» — and
 * get a final with that same look. The choice is stored with the file's certification
 * (App\Support\FileCertification) and applied here at conversion, on the one path the
 * preview, the seal positioner and the final merge all share, so they cannot differ.
 *
 * The size is a step in points added to every size in the document, not one size for
 * everything: a flat "14" would erase the difference between a heading, the body and a
 * table's small print.
 *
 * Conversion only, like App\Support\DocxPageMargins: the stored deliverable is never
 * rewritten. Unlike it, this reports failure (null) and the caller must not carry on —
 * a certified document may not quietly come out in a look nobody chose.
 */
class DocxTypography
{
    /**
     * The fonts installed on the converter (docker/fonts/), by the name Word gives
     * them. fonts() adds the ones the office uploaded; a name that is neither would be
     * silently substituted.
     */
    public const FONTS = [
        'Sakkal Majalla',
        'Simplified Arabic',
        'Times New Roman',
        'Arial',
        'Calibri',
    ];

    public const MIN_DELTA = -4;

    public const MAX_DELTA = 8;

    /** Word's own default size (10pt) when a document declares none, in half-points. */
    private const DEFAULT_HALF_POINTS = 20;

    /** Stepping down never takes text below 6pt, in half-points. */
    private const FLOOR_HALF_POINTS = 12;

    private const PARTS = '#^word/(document\d*|styles|numbering|header\d*|footer\d*|footnotes|endnotes)\.xml$#';

    /** Bullets and tick boxes are characters OF these fonts; another font draws junk. */
    private const SYMBOL_FONT = '/symbol|dings|MT Extra/i';

    /** @return list<string> every font the preview may offer, uploads included once proven */
    public static function fonts(): array
    {
        $uploaded = DocumentFont::query()
            ->where('status', DocumentFont::STATUS_READY)
            ->distinct()
            ->orderBy('family')
            ->pluck('family')
            ->all();

        return array_values(array_unique([...self::FONTS, ...$uploaded]));
    }

    /**
     * Whether a font already chosen can still be drawn. Looser than fonts(): while a
     * replacement file is being checked, documents confirmed in that font still merge.
     */
    public static function available(string $font): bool
    {
        return in_array($font, self::FONTS, true)
            || DocumentFont::query()->where('family', $font)->where('status', '!=', DocumentFont::STATUS_FAILED)->exists();
    }

    /**
     * A new choice in its stored shape, or null when the document keeps its own look.
     * A font that is not offered is dropped.
     *
     * @return array{font: string|null, font_size_delta: int}|null
     */
    public static function sanitize(mixed $font, mixed $delta): ?array
    {
        return self::shape(is_string($font) && in_array($font, self::fonts(), true) ? $font : null, $delta);
    }

    /**
     * A stored choice, font unchecked: one removed since must stop the merge
     * (DocumentMergeService::convert()), not vanish from it.
     *
     * @return array{font: string|null, font_size_delta: int}|null
     */
    public static function shape(mixed $font, mixed $delta): ?array
    {
        $font = is_string($font) && $font !== '' ? $font : null;
        $delta = is_numeric($delta) ? max(self::MIN_DELTA, min(self::MAX_DELTA, (int) $delta)) : 0;

        return $font === null && $delta === 0 ? null : ['font' => $font, 'font_size_delta' => $delta];
    }

    /** Only a .docx carries text we can restyle; a PDF or a scan is already drawn. */
    public static function supports(string $name): bool
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'docx';
    }

    /**
     * @param  string  $docx  the raw .docx bytes
     * @param  array{font: string|null, font_size_delta: int}  $typography
     * @return string|null the restyled .docx, or null when it could not be restyled
     */
    public static function apply(string $docx, array $typography): ?string
    {
        $base = tempnam(sys_get_temp_dir(), 'bahr-docx-');
        $path = $base.'.docx';

        try {
            $zip = new ZipArchive;

            if (file_put_contents($path, $docx) === false || $zip->open($path) !== true) {
                return null;
            }

            // Text that names no font of its own takes the defaults in styles.xml, so
            // without that part the choice would reach only some of the document.
            $styled = false;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);
                $xml = preg_match(self::PARTS, $name) ? $zip->getFromName($name) : false;

                if (! is_string($xml)) {
                    continue;
                }

                if ($name === 'word/styles.xml') {
                    $xml = self::withDefaults($xml);
                    $styled = $xml !== null;
                }

                $patched = $xml === null ? null : self::restyle($xml, $typography);

                if ($patched === null || ! $zip->addFromString($name, $patched)) {
                    $zip->unchangeAll();
                    $zip->close();

                    return null;
                }
            }

            if (! $zip->close() || ! $styled) {
                return null;
            }

            $bytes = file_get_contents($path);

            return $bytes === false ? null : $bytes;
        } finally {
            @unlink($path);
            @unlink($base);
        }
    }

    /** @param  array{font: string|null, font_size_delta: int}  $typography */
    private static function restyle(string $xml, array $typography): ?string
    {
        if ($typography['font'] !== null) {
            $xml = preg_replace_callback(
                '#<w:rFonts\b[^>]*>#',
                fn (array $tag): string => self::setFont($tag[0], $typography['font']),
                $xml,
            );
        }

        $step = $typography['font_size_delta'] * 2;

        if ($xml !== null && $step !== 0) {
            $xml = preg_replace_callback(
                '#(<w:sz(?:Cs)?\s+w:val=")(\d+)(")#',
                fn (array $size): string => $size[1]
                    .max(min((int) $size[2], self::FLOOR_HALF_POINTS), (int) $size[2] + $step)
                    .$size[3],
                $xml,
            );
        }

        // A line or table row locked to an exact height would cut the taller letters.
        if ($xml !== null && $step > 0) {
            $xml = preg_replace('#\b(w:lineRule|w:hRule)="exact"#', '$1="atLeast"', $xml);
        }

        return $xml;
    }

    /** Latin and Arabic both; the theme attributes go, because Word lets them win. */
    private static function setFont(string $tag, string $font): string
    {
        if (preg_match(self::SYMBOL_FONT, $tag) === 1) {
            return $tag;
        }

        $tag = (string) preg_replace('#\s+w:(ascii|hAnsi|cs|asciiTheme|hAnsiTheme|cstheme)="[^"]*"#', '', $tag);

        return str_replace(
            '<w:rFonts',
            sprintf(
                '<w:rFonts w:ascii="%1$s" w:hAnsi="%1$s" w:cs="%1$s"',
                htmlspecialchars($font, ENT_XML1 | ENT_QUOTES),
            ),
            $tag,
        );
    }

    /**
     * Make styles.xml state its default font and sizes, so text that names neither is
     * restyled with the rest. The values spelled out are the ones already in force.
     */
    private static function withDefaults(string $xml): ?string
    {
        $inner = preg_match('#<w:rPrDefault>\s*<w:rPr>(.*?)</w:rPr>\s*</w:rPrDefault>#s', $xml, $found) === 1
            ? $found[1]
            : '';

        if (! str_contains($inner, '<w:rFonts')) {
            $inner = '<w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman" w:cs="Times New Roman"/>'.$inner;
        }

        foreach (['w:sz', 'w:szCs'] as $element) {
            if (preg_match("#<{$element}\\s#", $inner) !== 1) {
                $inner .= "<{$element} w:val=\"".self::DEFAULT_HALF_POINTS.'"/>';
            }
        }

        $defaults = "<w:rPrDefault><w:rPr>{$inner}</w:rPr></w:rPrDefault>";

        // First match wins: replace what is there, else add it where it belongs.
        foreach ([
            '#<w:rPrDefault\s*/>|<w:rPrDefault>.*?</w:rPrDefault>#s' => fn (): string => $defaults,
            '#<w:docDefaults\s*/>#' => fn (): string => "<w:docDefaults>{$defaults}</w:docDefaults>",
            '#<w:docDefaults>#' => fn (): string => "<w:docDefaults>{$defaults}",
            '#<w:styles\b[^>]*(?<!/)>#' => fn (array $tag): string => "{$tag[0]}<w:docDefaults>{$defaults}</w:docDefaults>",
        ] as $pattern => $replacement) {
            $patched = preg_replace_callback($pattern, $replacement, $xml, 1, $count);

            if ($patched !== null && $count === 1) {
                return $patched;
            }
        }

        return null;
    }
}
