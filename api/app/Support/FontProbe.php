<?php

namespace App\Support;

use App\Models\DocumentFont;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use ZipArchive;

/** Asks the converter for one word in a font, and reads back which font drew it. */
class FontProbe
{
    public function draws(DocumentFont $font): bool
    {
        $pdf = Http::timeout(60)
            ->attach('files', $this->docx($font), 'font-probe.docx')
            ->post(config('services.gotenberg.url').'/forms/libreoffice/convert')
            ->throw()
            ->body();

        preg_match_all('#/BaseFont\s*/(?:[A-Z]{6}\+)?([^\s/<>\[\]()]+)#', $pdf, $found);
        $drawn = array_unique(array_map(rawurldecode(...), str_replace('#', '%', $found[1])));

        // Only this font: an older file of the same name without Arabic would show up
        // beside the one that stood in for its letters.
        return array_values($drawn) === [$font->postscript_name];
    }

    private function docx(DocumentFont $font): string
    {
        $name = htmlspecialchars($font->family, ENT_XML1 | ENT_QUOTES);
        $style = ($font->bold ? '<w:b/><w:bCs/>' : '').($font->italic ? '<w:i/><w:iCs/>' : '');
        [$direction, $text] = $font->has_arabic ? ['<w:rtl/>', 'ابتثجح'] : ['', 'Sample'];
        $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';

        $path = tempnam(sys_get_temp_dir(), 'bahr-font-');

        try {
            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not write the font probe.');
            }

            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
            $zip->addFromString('word/document.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><w:document {$w}><w:body><w:p><w:r><w:rPr><w:rFonts w:ascii=\"{$name}\" w:hAnsi=\"{$name}\" w:cs=\"{$name}\"/>{$style}{$direction}</w:rPr><w:t>{$text}</w:t></w:r></w:p></w:body></w:document>");
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }
}
