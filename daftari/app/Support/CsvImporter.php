<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

class CsvImporter
{
    /**
     * Reads a CSV or Excel (.xlsx/.xls) file from disk into raw rows (arrays of
     * trimmed strings, the first being the header row). Blank rows are dropped.
     */
    public static function readRaw(string $path, string $extension): array
    {
        $extension = strtolower($extension);

        if (in_array($extension, ['xlsx', 'xls'], true)) {
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
            $rows = [];
            $maxCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

            foreach (range(1, min($sheet->getHighestDataRow(), 5000)) as $r) {
                $line = [];
                for ($c = 1; $c <= $maxCol; $c++) {
                    $cell = $sheet->getCell([$c, $r]);
                    $v = $cell->getValue();
                    if (is_string($v) && str_starts_with($v, '=')) {
                        $v = $cell->getCalculatedValue();
                    } elseif (is_numeric($v) && \PhpOffice\PhpSpreadsheet\Shared\Date::isDateTime($cell)) {
                        $v = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $v)->format('Y-m-d');
                    }
                    $line[] = trim((string) $v);
                }
                if (count(array_filter($line, fn ($x) => $x !== '')) > 0) {
                    $rows[] = $line;
                }
            }

            return $rows;
        }

        $handle = fopen($path, 'r');
        if ($handle === false) {
            return [];
        }
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }
        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            $line = array_map(fn ($x) => trim((string) $x), $line);
            if (count(array_filter($line, fn ($x) => $x !== '')) > 0) {
                $rows[] = $line;
            }
        }
        fclose($handle);

        return $rows;
    }

    public static function normalizeHeader(string $column): string
    {
        return strtolower(trim(preg_replace('/[\s\-]+/', '_', $column)));
    }

    /** The file's header names exactly as written. */
    public static function headers(string $path, string $extension): array
    {
        return self::readRaw($path, $extension)[0] ?? [];
    }

    /**
     * Rows keyed by target field. $mapping is [target key => source column index]
     * (null/'' means "not in the file"); every target key is always present so
     * callers can read $row['name'] without isset checks.
     */
    public static function parseMapped(string $path, string $extension, array $mapping): array
    {
        $raw = self::readRaw($path, $extension);
        array_shift($raw);

        $rows = [];
        foreach ($raw as $line) {
            $row = [];
            foreach ($mapping as $key => $index) {
                $row[$key] = ($index === null || $index === '') ? '' : (string) ($line[(int) $index] ?? '');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Parses an uploaded CSV into an array of associative rows keyed by a
     * normalized version of the header row (lowercased, spaces/dashes to
     * underscores) so "VAT Number" and "vat_number" both map the same way.
     * Blank rows are skipped.
     */
    public static function parse(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'r');

        if ($handle === false) {
            return [];
        }

        // A UTF-8 BOM at the start of the file (common when a CSV is saved
        // from Excel) would otherwise get glued onto the first header name.
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $header = fgetcsv($handle);

        if ($header === false) {
            fclose($handle);

            return [];
        }

        $header = array_map(
            fn ($column) => strtolower(trim(preg_replace('/[\s\-]+/', '_', (string) $column))),
            $header
        );

        $rows = [];

        while (($line = fgetcsv($handle)) !== false) {
            if (count(array_filter($line, fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }

            $row = [];
            foreach ($header as $index => $column) {
                $row[$column] = trim((string) ($line[$index] ?? ''));
            }

            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }
}
