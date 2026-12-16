<?php

namespace App\Support;

use RuntimeException;

/**
 * Reads what we need to know about a .ttf/.otf from the file itself.
 *
 * The file name says nothing reliable (calibrib.ttf is Calibri Bold), and the name a
 * Word document asks for is the one inside the font. Whether it carries Arabic matters
 * just as much: the Calibri first installed here did not, and every Arabic word in a
 * Calibri document was quietly drawn in another font.
 */
final class FontFile
{
    private const ARABIC_BEH = 0x0628;

    private const NAME_FAMILY = 1;

    private const NAME_POSTSCRIPT = 6;

    private function __construct(private readonly string $bytes) {}

    /**
     * @return array{family: string, postscript_name: string, bold: bool, italic: bool, has_arabic: bool}|null
     *                                                                                                         null when it is not a single TrueType/OpenType font
     */
    public static function read(string $bytes): ?array
    {
        if (! in_array(substr($bytes, 0, 4), ["\x00\x01\x00\x00", 'OTTO', 'true'], true)) {
            return null;
        }

        try {
            return (new self($bytes))->describe();
        } catch (RuntimeException) {
            return null;
        }
    }

    private function describe(): ?array
    {
        $tables = [];

        for ($i = 0, $count = $this->u16(4); $i < $count; $i++) {
            $record = 12 + $i * 16;
            $tables[$this->slice($record, 4)] = $this->u32($record + 8);
        }

        if (! isset($tables['name'], $tables['head'], $tables['cmap'])) {
            return null;
        }

        $family = $this->name($tables['name'], self::NAME_FAMILY);
        $postscript = $this->name($tables['name'], self::NAME_POSTSCRIPT);

        if ($family === null || $postscript === null) {
            return null;
        }

        $style = $this->u16($tables['head'] + 44);

        return [
            'family' => $family,
            'postscript_name' => $postscript,
            'bold' => ($style & 1) === 1,
            'italic' => ($style & 2) === 2,
            'has_arabic' => $this->maps($tables['cmap'], self::ARABIC_BEH),
        ];
    }

    /** A Windows name record, English first: that is the name Word writes in a document. */
    private function name(int $table, int $id): ?string
    {
        $storage = $table + $this->u16($table + 4);
        $found = null;

        for ($i = 0, $count = $this->u16($table + 2); $i < $count; $i++) {
            $record = $table + 6 + $i * 12;

            if ($this->u16($record) !== 3 || $this->u16($record + 6) !== $id) {
                continue;
            }

            $english = $this->u16($record + 4) === 0x0409;

            if ($found === null || $english) {
                $raw = $this->slice($storage + $this->u16($record + 10), $this->u16($record + 8));
                $found = trim((string) mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE'));
            }

            if ($english) {
                break;
            }
        }

        return $found === null || $found === '' || mb_strlen($found) > 100 || preg_match('/[[:cntrl:]]/u', $found) === 1
            ? null
            : $found;
    }

    /** Whether the font has a glyph of its own for this character. */
    private function maps(int $cmap, int $char): bool
    {
        for ($i = 0, $count = $this->u16($cmap + 2); $i < $count; $i++) {
            $table = $cmap + $this->u32($cmap + 4 + $i * 8 + 4);

            $mapped = match ($this->u16($table)) {
                4 => $this->mapsInSegments($table, $char),
                12 => $this->mapsInGroups($table, $char),
                default => false,
            };

            if ($mapped) {
                return true;
            }
        }

        return false;
    }

    private function mapsInSegments(int $table, int $char): bool
    {
        $size = $this->u16($table + 6);

        for ($offset = 0; $offset < $size; $offset += 2) {
            if ($this->u16($table + 14 + $offset) < $char) {
                continue;
            }

            $start = $this->u16($table + 16 + $size + $offset);
            $delta = $this->u16($table + 16 + 2 * $size + $offset);
            $rangeAt = $table + 16 + 3 * $size + $offset;
            $range = $this->u16($rangeAt);

            if ($start > $char) {
                return false;
            }

            $glyph = $range === 0
                ? ($char + $delta) & 0xFFFF
                : $this->u16($rangeAt + $range + 2 * ($char - $start));

            return $glyph !== 0;
        }

        return false;
    }

    private function mapsInGroups(int $table, int $char): bool
    {
        for ($i = 0, $count = min($this->u32($table + 12), 100000); $i < $count; $i++) {
            $group = $table + 16 + $i * 12;

            if ($this->u32($group) <= $char && $char <= $this->u32($group + 4)) {
                return $this->u32($group + 8) + $char - $this->u32($group) !== 0;
            }
        }

        return false;
    }

    private function u16(int $offset): int
    {
        return unpack('n', $this->slice($offset, 2))[1];
    }

    private function u32(int $offset): int
    {
        return unpack('N', $this->slice($offset, 4))[1];
    }

    private function slice(int $offset, int $length): string
    {
        if ($offset < 0 || $offset + $length > strlen($this->bytes)) {
            throw new RuntimeException('The font file is cut short.');
        }

        return substr($this->bytes, $offset, $length);
    }
}
