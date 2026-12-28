<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\OLERead;
use RuntimeException;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * EA-1 (S-03): checks a spreadsheet file before anything loads it, so a small file cannot make the server
 * build an enormous sheet in memory. Excel and ODS files are zip archives: what they unpack to is checked
 * first, then the size of the sheet the request would load. Measured on PHP 8.5: about 0.7 KB of memory per
 * cell for a values-only read, so the defaults keep a read well inside the host's 128 MB.
 */
final class ImportGuard
{
    public const TOO_BIG_MESSAGE = 'That file unpacks to more than this can read at once. Split it into smaller files, or save only the sheets you need.';

    private const READERS = ['xlsx' => IOFactory::READER_XLSX, 'xls' => IOFactory::READER_XLS, 'ods' => IOFactory::READER_ODS];

    public const TOO_MANY_PARTS_MESSAGE = 'That file holds more text entries or cell formats than this can read at once. Open it in your spreadsheet program, save a copy with only the data you need, and import that.';

    private const MAX_ENTRIES = 5000;

    /**
     * Parts the reader holds whole in memory, and the most XML elements each may have. Bytes alone do not bound
     * memory: what costs is the number of items (a short string, a cell format, a nested element), each a PHP value
     * or object. Measured on PHP 8.5 under 128 MB (S-03, 2026-11-30): a cell format costs about 5 KB on the full read
     * (16,000 reach 114 MB), a million tiny shared strings about 55 MB, and ODS content about 11 bytes of memory per
     * byte of small elements. With every part at its limit and the 32 MB unpacked budget full, the worst file measured
     * peaked at 101 MB. A real 100,000-cell sheet, the most either import path accepts, stays well under every limit
     * (4.7 MB unpacked as xlsx; 211,000 content elements as ODS).
     */
    public const PART_ELEMENT_LIMITS = [
        'xlsx' => ['xl/sharedStrings.xml' => 600_000, 'xl/styles.xml' => 5_000],
        'ods' => ['content.xml' => 300_000, 'styles.xml' => 100_000],
    ];

    /**
     * Legacy .xls (BIFF8) files are not archives: the reader builds one PHP array per shared string (about 430 bytes
     * each) and one style per cell-format record, and it trusts the string count the file declares. So the declared
     * counts are read from the record headers first (the file is at most 10 MB) and bounded like the xlsx parts.
     * 60,000 strings is the whole-workbook import's own cell limit.
     */
    public const XLS_RECORD_LIMITS = ['strings' => 60_000, 'formats' => 5_000, 'fonts' => 5_000];

    private const ODS_TABLE = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';

    /** Past the last row an ODS sheet can have, and small enough that no file's total can leave the integer range. */
    private const ODS_FARTHEST = 2_000_000;

    private const XLS_SST = 0x00FC;

    private const XLS_XF = 0x00E0;

    private const XLS_FONT = 0x0031;

    /**
     * @throws ImportRefused
     */
    public static function checkArchive(string $path, string $extension): void
    {
        if ($extension === 'xls') {
            self::checkXls($path);

            return;
        }
        if (! in_array($extension, ['xlsx', 'ods'], true)) {
            return;
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return; // not an archive: the reader will refuse it as unreadable
        }

        try {
            $limit = max(1, (int) config('sheet.import_max_unpacked_mb', 32)) * 1024 * 1024;
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new ImportRefused(self::TOO_BIG_MESSAGE);
            }

            $unpacked = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $unpacked += (int) ($zip->statIndex($i)['size'] ?? 0);
                if ($unpacked > $limit) {
                    throw new ImportRefused(self::TOO_BIG_MESSAGE);
                }
            }

            foreach (self::PART_ELEMENT_LIMITS[$extension] as $part => $max) {
                if ($zip->locateName($part) !== false && self::elementsIn($path, $part, $max) > $max) {
                    throw new ImportRefused(self::TOO_MANY_PARTS_MESSAGE);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Walks the workbook stream's record headers and refuses a file that declares more shared strings, cell formats
     * or fonts than XLS_RECORD_LIMITS. Nothing is built from the records.
     *
     * @throws ImportRefused
     */
    private static function checkXls(string $path): void
    {
        try {
            $ole = new OLERead;
            $ole->read($path);
            $stream = (string) $ole->getStream($ole->wrkbook);
        } catch (Throwable) {
            return; // not a readable .xls: the reader refuses it itself
        }

        $limits = self::xlsLimits();
        $counts = ['strings' => 0, 'formats' => 0, 'fonts' => 0];
        $length = strlen($stream);
        for ($pos = 0; $pos + 4 <= $length;) {
            $header = unpack('vtype/vsize', $stream, $pos);
            $type = (int) $header['type'];
            if ($type === self::XLS_SST && $pos + 12 <= $length) {
                // offset 4 of the record: the number of unique strings that follow, which the reader loops over.
                $counts['strings'] = max($counts['strings'], (int) unpack('V', $stream, $pos + 8)[1]);
            } elseif ($type === self::XLS_XF) {
                $counts['formats']++;
            } elseif ($type === self::XLS_FONT) {
                $counts['fonts']++;
            }
            foreach ($limits as $what => $max) {
                if ($counts[$what] > $max) {
                    throw new ImportRefused(self::TOO_MANY_PARTS_MESSAGE);
                }
            }
            $pos += 4 + (int) $header['size'];
        }
    }

    /**
     * XLS_RECORD_LIMITS, each lowerable (never raisable) through `sheet.import_xls_limits`.
     *
     * @return array{strings: int, formats: int, fonts: int}
     */
    public static function xlsLimits(): array
    {
        $override = (array) config('sheet.import_xls_limits', []);
        $limits = self::XLS_RECORD_LIMITS;
        foreach ($limits as $what => $max) {
            if (isset($override[$what]) && is_numeric($override[$what])) {
                $limits[$what] = max(0, min($max, (int) $override[$what]));
            }
        }

        return $limits;
    }

    /**
     * Counts a part's elements with a streaming reader (constant memory), stopping once past $max.
     */
    private static function elementsIn(string $archive, string $part, int $max): int
    {
        $reader = new XMLReader;
        // LIBXML_NONET: never fetch anything named inside the file.
        if (! @$reader->open('zip://'.$archive.'#'.$part, null, LIBXML_NONET | LIBXML_COMPACT)) {
            return 0; // unreadable: the reader refuses the file itself
        }

        $count = 0;
        try {
            while (@$reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && ++$count > $max) {
                    break;
                }
            }
        } finally {
            $reader->close();
        }

        return $count;
    }

    /**
     * The first sheet's name and the number of cells its used area spans (rows x columns), read without loading it.
     *
     * @return array{name: string, cells: int}
     *
     * @throws ImportRefused
     */
    public static function firstSheet(string $path, string $extension): array
    {
        self::checkArchive($path, $extension);

        $info = self::sheets($path, $extension)[0] ?? null;
        if ($info === null) {
            return ['name' => '', 'cells' => 0];
        }

        $cells = $info['rows'] * $info['columns'];
        $limit = (int) config('sheet.import_first_sheet_max_cells', 100000);
        if ($limit > 0 && $cells > $limit) {
            throw new ImportRefused(sprintf(
                'The first sheet spans %s cells from its first to its last used cell; this can import up to %s at once. Remove empty rows and columns far from the data, or split the sheet.',
                number_format($cells), number_format($limit),
            ));
        }

        return ['name' => $info['name'], 'cells' => $cells];
    }

    /**
     * Every sheet's name and how far its used area reaches, read without loading the file. ODS files are measured here:
     * PhpSpreadsheet 5.14's listWorksheetInfo() refuses a sheet with a blank row (an empty table:table-row element),
     * which ordinary files have and its own writer makes.
     *
     * @return list<array{name: string, rows: int, columns: int}>
     */
    public static function sheets(string $path, string $extension): array
    {
        if ($extension === 'ods') {
            return self::odsSheets($path);
        }

        return array_map(
            fn (array $sheet): array => ['name' => (string) $sheet['worksheetName'], 'rows' => (int) $sheet['totalRows'], 'columns' => (int) $sheet['totalColumns']],
            array_values(IOFactory::createReader(self::READERS[$extension])->listWorksheetInfo($path)),
        );
    }

    /**
     * @return list<array{name: string, rows: int, columns: int}>
     *
     * @throws RuntimeException when the file is not a readable ODS workbook
     */
    private static function odsSheets(string $path): array
    {
        $reader = new XMLReader;
        // LIBXML_NONET: never fetch anything named inside the file.
        if (! @$reader->open('zip://'.$path.'#content.xml', null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('The ODS file has no content to read.');
        }

        $sheets = [];
        $at = -1;
        $row = $column = 0;
        try {
            $more = @$reader->read();
            while ($more) {
                $skip = false;
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->namespaceURI === self::ODS_TABLE) {
                    if ($reader->localName === 'table') {
                        $sheets[++$at] = ['name' => (string) $reader->getAttribute('table:name'), 'rows' => 0, 'columns' => 0];
                        $row = 0;
                    } elseif ($at >= 0 && $reader->localName === 'table-row') {
                        $row = self::advance($row, $reader->getAttribute('table:number-rows-repeated'));
                        $column = 0;
                    } elseif ($at >= 0 && in_array($reader->localName, ['table-cell', 'covered-table-cell'], true)) {
                        $column = self::advance($column, $reader->getAttribute('table:number-columns-repeated'));
                        // Only a cell with something in it extends the used area; what is inside it is not walked.
                        if ($reader->localName === 'table-cell' && ! $reader->isEmptyElement) {
                            $sheets[$at] = ['name' => $sheets[$at]['name'], 'rows' => $row, 'columns' => max($sheets[$at]['columns'], $column)];
                            $skip = true;
                        }
                    }
                }
                $more = $skip ? @$reader->next() : @$reader->read();
            }
        } finally {
            $reader->close();
        }

        if ($sheets === []) {
            throw new RuntimeException('The ODS file holds no sheets.');
        }

        return array_values($sheets);
    }

    /** Moves on by a repeat count from the file, never past ODS_FARTHEST. */
    private static function advance(int $from, ?string $repeated): int
    {
        return min(self::ODS_FARTHEST, $from + min(self::ODS_FARTHEST, max(1, (int) $repeated)));
    }
}
