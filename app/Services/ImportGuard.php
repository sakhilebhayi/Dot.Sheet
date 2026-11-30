<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\IOFactory;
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
     * @throws ImportRefused
     */
    public static function checkArchive(string $path, string $extension): void
    {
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

        $info = IOFactory::createReader(self::READERS[$extension])->listWorksheetInfo($path)[0] ?? null;
        if ($info === null) {
            return ['name' => '', 'cells' => 0];
        }

        $cells = (int) $info['totalRows'] * (int) $info['totalColumns'];
        $limit = (int) config('sheet.import_first_sheet_max_cells', 100000);
        if ($limit > 0 && $cells > $limit) {
            throw new ImportRefused(sprintf(
                'The first sheet spans %s cells from its first to its last used cell; this can import up to %s at once. Remove empty rows and columns far from the data, or split the sheet.',
                number_format($cells), number_format($limit),
            ));
        }

        return ['name' => (string) $info['worksheetName'], 'cells' => $cells];
    }
}
