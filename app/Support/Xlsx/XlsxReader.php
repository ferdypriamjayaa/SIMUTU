<?php

namespace App\Support\Xlsx;

use SimpleXMLElement;
use Throwable;

/**
 * Reads the cell values of an uploaded .xlsx without ext-zip: the archive is
 * parsed from its central directory and each part is inflated. Sheets are
 * found through the workbook relationships, so files saved again by Excel
 * (shared strings, other part names) read the same as SIMUTU's own.
 */
class XlsxReader
{
    /** Largest total size of the unpacked parts; guards against zip bombs. */
    public const MAX_UNPACKED_BYTES = 20 * 1024 * 1024;

    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const OFFICE_RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const PACKAGE_RELATIONSHIPS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const UNREADABLE = 'Berkas bukan file Excel (.xlsx) yang valid atau dilindungi kata sandi. Simpan ulang sebagai "Excel Workbook (.xlsx)" tanpa kata sandi.';

    /**
     * Sheet name => row number => column number (1-based) => value. A value
     * is a string (text, formula text result, error code), float (number or
     * date serial), bool, or null for an empty cell.
     *
     * @return array<string, array<int, array<int, string|float|bool|null>>>
     *
     * @throws XlsxReadException
     */
    public static function read(string $path): array
    {
        $bytes = @file_get_contents($path);

        if ($bytes === false || ! str_starts_with($bytes, "PK\x03\x04")) {
            throw new XlsxReadException(self::UNREADABLE);
        }

        try {
            $entries = self::entries($bytes);
            $part = fn (string $name) => isset($entries[$name]) ? self::inflate($bytes, $entries[$name]) : null;

            $workbook = self::xml($part('xl/workbook.xml'));
            $targets = [];
            foreach (self::xml($part('xl/_rels/workbook.xml.rels'))->children(self::PACKAGE_RELATIONSHIPS)->Relationship as $relationship) {
                $targets[(string) $relationship->attributes()['Id']] = self::partName((string) $relationship->attributes()['Target']);
            }

            $sharedStrings = [];
            if (($shared = $part('xl/sharedStrings.xml')) !== null) {
                foreach (self::xml($shared)->children(self::MAIN)->si as $item) {
                    $sharedStrings[] = self::text($item);
                }
            }

            $sheets = [];
            foreach ($workbook->children(self::MAIN)->sheets->sheet as $sheet) {
                $id = (string) $sheet->attributes(self::OFFICE_RELATIONSHIPS)['id'];
                $xml = isset($targets[$id]) ? $part($targets[$id]) : null;
                $sheets[(string) $sheet->attributes()['name']] = $xml === null ? [] : self::rows(self::xml($xml), $sharedStrings);
            }
        } catch (XlsxReadException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new XlsxReadException(self::UNREADABLE);
        }

        return $sheets;
    }

    /**
     * Archive entries by name, from the central directory.
     *
     * @return array<string, array{method: int, offset: int, compressed: int, size: int, crc: int}>
     */
    private static function entries(string $bytes): array
    {
        $end = strrpos($bytes, "PK\x05\x06");

        if ($end === false || strlen($bytes) < $end + 22) {
            throw new XlsxReadException(self::UNREADABLE);
        }

        $eocd = unpack('Vsig/vdisk/vcddisk/ventries/vtotal/Vsize/Voffset', substr($bytes, $end, 20));
        $position = $eocd['offset'];
        $entries = [];
        $unpacked = 0;

        for ($i = 0; $i < $eocd['total']; $i++) {
            $entry = unpack('Vsig/vmade/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen/vclen/vdisk/vint/Vext/Voffset', substr($bytes, $position, 46));

            if ($entry === false || $entry['sig'] !== 0x02014B50) {
                throw new XlsxReadException(self::UNREADABLE);
            }

            // Bit 0: encrypted entry.
            if ($entry['flags'] & 1) {
                throw new XlsxReadException(self::UNREADABLE);
            }

            $unpacked += $entry['size'];

            if ($unpacked > self::MAX_UNPACKED_BYTES) {
                throw new XlsxReadException('Isi berkas terlalu besar untuk diimpor.');
            }

            $entries[substr($bytes, $position + 46, $entry['nlen'])] = [
                'method' => $entry['method'],
                'offset' => $entry['offset'],
                'compressed' => $entry['csize'],
                'size' => $entry['size'],
                'crc' => $entry['crc'],
            ];
            $position += 46 + $entry['nlen'] + $entry['elen'] + $entry['clen'];
        }

        return $entries;
    }

    /**
     * @param  array{method: int, offset: int, compressed: int, size: int, crc: int}  $entry
     */
    private static function inflate(string $bytes, array $entry): string
    {
        $local = unpack('Vsig/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen', substr($bytes, $entry['offset'], 30));

        if ($local === false || $local['sig'] !== 0x04034B50) {
            throw new XlsxReadException(self::UNREADABLE);
        }

        $data = substr($bytes, $entry['offset'] + 30 + $local['nlen'] + $local['elen'], $entry['compressed']);

        $contents = match ($entry['method']) {
            0 => $data,
            // Never inflate past the declared size, whatever the stream claims.
            8 => $entry['size'] === 0 ? '' : @gzinflate($data, $entry['size']),
            default => false,
        };

        if ($contents === false || strlen($contents) !== $entry['size'] || crc32($contents) !== $entry['crc']) {
            throw new XlsxReadException(self::UNREADABLE);
        }

        return $contents;
    }

    private static function xml(?string $contents): SimpleXMLElement
    {
        if ($contents === null) {
            throw new XlsxReadException(self::UNREADABLE);
        }

        return new SimpleXMLElement($contents, LIBXML_NONET);
    }

    /** "worksheets/sheet1.xml" or "/xl/worksheets/sheet1.xml" => "xl/worksheets/sheet1.xml". */
    private static function partName(string $target): string
    {
        return str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
    }

    /** Text of a shared or inline string: plain, or rich text runs (phonetic hints left out). */
    private static function text(SimpleXMLElement $item): string
    {
        $item = $item->children(self::MAIN);
        $text = isset($item->t) ? (string) $item->t : '';

        foreach ($item->r as $run) {
            $text .= (string) $run->children(self::MAIN)->t;
        }

        return $text;
    }

    /**
     * @param  list<string>  $sharedStrings
     * @return array<int, array<int, string|float|bool|null>>
     */
    private static function rows(SimpleXMLElement $sheet, array $sharedStrings): array
    {
        $rows = [];
        $rowNumber = 0;

        foreach ($sheet->children(self::MAIN)->sheetData->row as $row) {
            // Attributes go through attributes(): array access only sees the namespace given to children().
            $rowNumber = isset($row->attributes()['r']) ? (int) $row->attributes()['r'] : $rowNumber + 1;
            $column = 0;
            $cells = [];

            foreach ($row->children(self::MAIN)->c as $cell) {
                // The reference is optional; without it the cell follows the previous one.
                $attributes = $cell->attributes();
                $column = isset($attributes['r']) && preg_match('/^([A-Z]+)\d+$/', (string) $attributes['r'], $ref)
                    ? self::columnNumber($ref[1])
                    : $column + 1;
                $children = $cell->children(self::MAIN);
                $raw = isset($children->v) ? (string) $children->v : null;

                $cells[$column] = match ((string) $attributes['t']) {
                    's' => $raw === null ? null : ($sharedStrings[(int) $raw] ?? null),
                    'inlineStr' => isset($children->is) ? self::text($children->is) : null,
                    'str', 'e', 'd' => $raw,
                    'b' => $raw === null ? null : $raw === '1',
                    default => $raw === null || ! is_numeric($raw) ? null : (float) $raw,
                };
            }

            $rows[$rowNumber] = $cells;
        }

        return $rows;
    }

    private static function columnNumber(string $letters): int
    {
        $number = 0;

        foreach (str_split($letters) as $letter) {
            $number = $number * 26 + ord($letter) - 64;
        }

        return $number;
    }
}
