<?php

namespace Tests\Unit;

use App\Support\DocxTypography;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class DocxTypographyTest extends TestCase
{
    private const STYLES = '<w:styles xmlns:w="w"><w:docDefaults><w:rPrDefault><w:rPr>'
        .'<w:rFonts w:asciiTheme="minorHAnsi" w:hAnsiTheme="minorHAnsi" w:cstheme="minorBidi"/><w:sz w:val="22"/><w:szCs w:val="22"/>'
        .'</w:rPr></w:rPrDefault></w:docDefaults></w:styles>';

    public function test_the_font_replaces_every_text_font_and_leaves_symbols_alone(): void
    {
        $docx = $this->docx([
            'word/styles.xml' => self::STYLES,
            'word/document.xml' => '<w:r><w:rPr><w:rFonts w:hint="cs" w:ascii="Calibri" w:cs="Calibri"/></w:rPr></w:r>'
                .'<w:r><w:rPr><w:rFonts w:ascii="Wingdings" w:hAnsi="Wingdings"/></w:rPr></w:r>',
        ]);

        $result = DocxTypography::apply($docx, ['font' => 'Arial', 'font_size_delta' => 0]);

        $this->assertSame(
            '<w:r><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial" w:hint="cs"/></w:rPr></w:r>'
                .'<w:r><w:rPr><w:rFonts w:ascii="Wingdings" w:hAnsi="Wingdings"/></w:rPr></w:r>',
            $this->part($result, 'word/document.xml'),
        );
        $styles = $this->part($result, 'word/styles.xml');
        $this->assertStringContainsString('w:cs="Arial"', $styles);
        $this->assertStringNotContainsString('Theme', $styles, 'A theme font would win over the chosen one.');
        $this->assertStringContainsString('<w:sz w:val="22"/>', $styles, 'The size was not asked to change.');
    }

    public function test_the_size_steps_every_size_so_headings_stay_larger(): void
    {
        $docx = $this->docx([
            'word/styles.xml' => self::STYLES,
            'word/document.xml' => '<w:spacing w:line="240" w:lineRule="exact"/><w:sz w:val="32"/><w:szCs w:val="24"/>',
        ]);

        $larger = DocxTypography::apply($docx, ['font' => null, 'font_size_delta' => 2]);
        $this->assertSame(
            '<w:spacing w:line="240" w:lineRule="atLeast"/><w:sz w:val="36"/><w:szCs w:val="28"/>',
            $this->part($larger, 'word/document.xml'),
        );
        $this->assertStringContainsString('<w:sz w:val="26"/>', $this->part($larger, 'word/styles.xml'));
        $this->assertStringContainsString('minorBidi', $this->part($larger, 'word/styles.xml'), 'The font was not asked to change.');
    }

    public function test_stepping_down_stops_at_a_readable_size(): void
    {
        $docx = $this->docx([
            'word/styles.xml' => self::STYLES,
            'word/document.xml' => '<w:sz w:val="16"/><w:sz w:val="8"/>',
        ]);

        $this->assertSame(
            '<w:sz w:val="12"/><w:sz w:val="8"/>',
            $this->part(DocxTypography::apply($docx, ['font' => null, 'font_size_delta' => -4]), 'word/document.xml'),
        );
    }

    /** Text that names no font or size must still take the choice. */
    public function test_missing_document_defaults_are_stated(): void
    {
        foreach (['<w:styles xmlns:w="w"></w:styles>', '<w:styles xmlns:w="w"><w:docDefaults><w:rPrDefault/></w:docDefaults></w:styles>'] as $styles) {
            $result = DocxTypography::apply(
                $this->docx(['word/styles.xml' => $styles, 'word/document.xml' => '<w:t>نص</w:t>']),
                ['font' => 'Arial', 'font_size_delta' => 1],
            );

            $this->assertStringContainsString(
                '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial"/><w:sz w:val="22"/><w:szCs w:val="22"/></w:rPr></w:rPrDefault></w:docDefaults>',
                $this->part($result, 'word/styles.xml'),
            );
        }
    }

    public function test_a_file_that_cannot_be_restyled_says_so(): void
    {
        $choice = ['font' => 'Arial', 'font_size_delta' => 0];

        $this->assertNull(DocxTypography::apply('not a zip', $choice));
        $this->assertNull(DocxTypography::apply($this->docx(['word/document.xml' => '<w:t/>']), $choice));
    }

    public function test_only_offered_fonts_and_sizes_are_kept(): void
    {
        $this->assertNull(DocxTypography::sanitize(null, 0));
        $this->assertNull(DocxTypography::sanitize('Comic Sans MS', null));
        $this->assertSame(['font' => 'Arial', 'font_size_delta' => 0], DocxTypography::sanitize('Arial', null));
        $this->assertSame(['font' => null, 'font_size_delta' => 8], DocxTypography::sanitize(null, '99'));
    }

    /** @param  array<string, string>  $parts */
    private function docx(array $parts): string
    {
        $path = tempnam(sys_get_temp_dir(), 'typography-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($parts as $name => $xml) {
            $zip->addFromString($name, $xml);
        }
        $zip->close();
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    private function part(?string $docx, string $name): string
    {
        $this->assertNotNull($docx);
        $path = tempnam(sys_get_temp_dir(), 'typography-');
        file_put_contents($path, $docx);
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = $zip->getFromName($name);
        $zip->close();
        unlink($path);

        return $xml;
    }
}
