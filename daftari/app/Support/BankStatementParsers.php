<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Statement parsers for the bank-reconciliation import beyond CSV/PDF:
 * Excel workbooks (what most Saudi banks export), SWIFT MT940 and OFX/QFX.
 * Every parser returns rows shaped like the CSV import's —
 * ['date' => 'Y-m-d', 'description' => string, 'reference' => ?string,
 *  'amount' => string] — where a positive amount is money in and a negative
 * one money out, so the controller's per-row mapping/duplicate handling
 * applies unchanged.
 */
class BankStatementParsers
{
    /** Extensions that are routed to a parser here (everything else keeps its old path). */
    public const SPREADSHEET = ['xlsx', 'xls'];

    public const MT940 = ['sta', 'mt940', 'swi'];

    public const OFX = ['ofx', 'qfx'];

    public static function handles(UploadedFile $file): bool
    {
        return self::kind($file) !== null;
    }

    public static function kind(UploadedFile $file): ?string
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (in_array($ext, self::SPREADSHEET, true)) {
            return 'spreadsheet';
        }
        if (in_array($ext, self::MT940, true)) {
            return 'mt940';
        }
        if (in_array($ext, self::OFX, true)) {
            return 'ofx';
        }
        // A .txt/.sta whose content is clearly MT940 or OFX.
        if (in_array($ext, ['txt', ''], true)) {
            $head = (string) @file_get_contents($file->getRealPath(), false, null, 0, 4096);
            if (str_contains($head, ':20:') && str_contains($head, ':61:')) {
                return 'mt940';
            }
            if (stripos($head, '<OFX>') !== false || stripos($head, 'OFXHEADER') !== false) {
                return 'ofx';
            }
        }

        return null;
    }

    public static function parse(UploadedFile $file): array
    {
        return match (self::kind($file)) {
            'spreadsheet' => self::parseSpreadsheet($file),
            'mt940' => self::parseMt940((string) file_get_contents($file->getRealPath())),
            'ofx' => self::parseOfx((string) file_get_contents($file->getRealPath())),
            default => [],
        };
    }

    // ---------------------------------------------------------------- Excel

    private const HEADER_WORDS = [
        'date' => ['date', 'transaction date', 'trans date', 'posting date', 'value date', 'booking date', 'التاريخ', 'تاريخ', 'تاريخ العملية'],
        'description' => ['description', 'details', 'narration', 'narrative', 'particulars', 'remarks', 'transaction details', 'البيان', 'الوصف', 'التفاصيل', 'ملاحظات'],
        'reference' => ['reference', 'ref', 'ref no', 'reference no', 'cheque no', 'check no', 'transaction id', 'transaction ref', 'رقم المرجع', 'المرجع', 'رقم العملية'],
        'amount' => ['amount', 'transaction amount', 'المبلغ'],
        'debit' => ['debit', 'withdrawal', 'withdrawals', 'paid out', 'money out', 'مدين', 'سحب', 'المسحوبات'],
        'credit' => ['credit', 'deposit', 'deposits', 'paid in', 'money in', 'دائن', 'إيداع', 'الإيداعات'],
    ];

    public static function parseSpreadsheet(UploadedFile $file): array
    {
        $sheet = IOFactory::load($file->getRealPath())->getActiveSheet();
        $maxRow = min($sheet->getHighestDataRow(), 5000);
        $maxCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        $cell = function (int $row, int $col) use ($sheet) {
            $c = $sheet->getCell([$col, $row]);
            $v = $c->getValue();
            if (is_numeric($v) && ExcelDate::isDateTime($c)) {
                return ExcelDate::excelToDateTimeObject((float) $v)->format('Y-m-d');
            }
            // Formulas: take the computed value.
            if (is_string($v) && str_starts_with($v, '=')) {
                $v = $c->getCalculatedValue();
            }

            return is_string($v) ? trim($v) : $v;
        };

        // The header row is the first one (within the top 25) naming a date
        // column and at least one amount-like column.
        $map = null;
        $headerRow = null;
        for ($r = 1; $r <= min(25, $maxRow) && ! $map; $r++) {
            $found = [];
            for ($c = 1; $c <= $maxCol; $c++) {
                $label = mb_strtolower(trim((string) $cell($r, $c)));
                foreach (self::HEADER_WORDS as $field => $words) {
                    if ($label !== '' && ! isset($found[$field]) && in_array($label, $words, true)) {
                        $found[$field] = $c;
                    }
                }
            }
            if (isset($found['date']) && (isset($found['amount']) || isset($found['debit']) || isset($found['credit']))) {
                $map = $found;
                $headerRow = $r;
            }
        }

        if (! $map) {
            return [];
        }

        $rows = [];
        for ($r = $headerRow + 1; $r <= $maxRow; $r++) {
            $date = self::normalizeDate($cell($r, $map['date']));
            if ($date === null) {
                continue; // blank, totals, notes
            }

            if (isset($map['amount'])) {
                $amount = self::number($cell($r, $map['amount']));
            } else {
                $debit = isset($map['debit']) ? (self::number($cell($r, $map['debit'])) ?? 0.0) : 0.0;
                $credit = isset($map['credit']) ? (self::number($cell($r, $map['credit'])) ?? 0.0) : 0.0;
                $amount = ($debit != 0.0 || $credit != 0.0) ? $credit - abs($debit) : null;
            }
            if ($amount === null || $amount == 0.0) {
                continue;
            }

            $rows[] = [
                'date' => $date,
                'description' => isset($map['description']) ? (string) $cell($r, $map['description']) : '',
                'reference' => isset($map['reference']) && $cell($r, $map['reference']) !== null && $cell($r, $map['reference']) !== '' ? (string) $cell($r, $map['reference']) : null,
                'amount' => number_format($amount, 2, '.', ''),
            ];
        }

        return $rows;
    }

    // ---------------------------------------------------------------- MT940

    public static function parseMt940(string $content): array
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $lines = explode("\n", $content);

        $rows = [];
        $current = null;
        $flush = function () use (&$rows, &$current) {
            if ($current) {
                $rows[] = [
                    'date' => $current['date'],
                    'description' => trim(preg_replace('/\s+/', ' ', $current['description'])),
                    'reference' => $current['reference'],
                    'amount' => number_format($current['amount'], 2, '.', ''),
                ];
                $current = null;
            }
        };

        foreach ($lines as $line) {
            if (str_starts_with($line, ':61:')) {
                $flush();
                // :61:YYMMDD[MMDD](C|D|RC|RD)[funds code]amount,dd N<type><customer ref>[//bank ref]
                if (preg_match('/^:61:(\d{6})(?:\d{4})?(R?[CD])[A-Z]?(\d+,\d*)N[A-Z0-9]{3}([^\/\n]*)(?:\/\/(.*))?/', $line, $m)) {
                    $yy = (int) substr($m[1], 0, 2);
                    $date = sprintf('%04d-%s-%s', $yy >= 70 ? 1900 + $yy : 2000 + $yy, substr($m[1], 2, 2), substr($m[1], 4, 2));
                    $amount = (float) str_replace(',', '.', $m[3]);
                    // C / RD (reversal of debit) add money; D / RC take it out.
                    $isCredit = in_array($m[2], ['C', 'RD'], true);
                    $ref = trim($m[4] ?? '');
                    $current = [
                        'date' => $date,
                        'amount' => $isCredit ? $amount : -$amount,
                        'reference' => ($ref !== '' && strtoupper($ref) !== 'NONREF') ? $ref : (isset($m[5]) && trim($m[5]) !== '' ? trim($m[5]) : null),
                        'description' => '',
                    ];
                }
            } elseif ($current && str_starts_with($line, ':86:')) {
                $current['description'] .= ' '.substr($line, 4);
            } elseif ($current && $line !== '' && ! str_starts_with($line, ':') && ! str_starts_with($line, '-}')) {
                // continuation of a :86: narrative
                $current['description'] .= ' '.$line;
            } elseif ($current && str_starts_with($line, ':') && ! str_starts_with($line, ':86:')) {
                $flush();
            }
        }
        $flush();

        // Structured :86: fields (?20..?29 / /NAME/) are left as the raw
        // narrative; strip the German "?NN" subfield markers for readability.
        foreach ($rows as &$row) {
            $row['description'] = trim(preg_replace('/\?\d{2}/', ' ', $row['description']));
            $row['description'] = trim(preg_replace('/\s+/', ' ', $row['description']));
        }

        return $rows;
    }

    // ------------------------------------------------------------------ OFX

    public static function parseOfx(string $content): array
    {
        $rows = [];
        if (! preg_match_all('/<STMTTRN>(.*?)(?:<\/STMTTRN>|(?=<STMTTRN>)|(?=<\/BANKTRANLIST>))/is', $content, $blocks)) {
            return [];
        }

        $tag = fn (string $block, string $name) => preg_match('/<'.$name.'>\s*([^<\r\n]*)/i', $block, $m) ? trim(html_entity_decode($m[1])) : null;

        foreach ($blocks[1] as $block) {
            $posted = $tag($block, 'DTPOSTED');
            $amount = $tag($block, 'TRNAMT');
            if ($posted === null || $amount === null || ! preg_match('/^(\d{4})(\d{2})(\d{2})/', $posted, $d)) {
                continue;
            }
            $amount = (float) str_replace(',', '.', $amount);
            if ($amount == 0.0) {
                continue;
            }
            $name = $tag($block, 'NAME');
            $memo = $tag($block, 'MEMO');
            $rows[] = [
                'date' => "{$d[1]}-{$d[2]}-{$d[3]}",
                'description' => trim(implode(' - ', array_filter([$name, $memo !== $name ? $memo : null]))),
                'reference' => $tag($block, 'CHECKNUM') ?: $tag($block, 'FITID') ?: null,
                'amount' => number_format($amount, 2, '.', ''),
            ];
        }

        return $rows;
    }

    // -------------------------------------------------------------- helpers

    private static function normalizeDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = trim((string) $value);
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd/m/y', 'm/d/Y', 'd.m.Y', 'Ymd', 'd M Y', 'd-M-Y', 'Y/m/d'] as $format) {
            $dt = \DateTime::createFromFormat('!'.$format, $value);
            $errors = \DateTime::getLastErrors();
            if ($dt && (! $errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                $year = (int) $dt->format('Y');
                if ($year >= 1990 && $year <= 2100) {
                    return $dt->format('Y-m-d');
                }
            }
        }
        // ISO with a time part
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ]/', $value, $m)) {
            return $m[1];
        }

        return null;
    }

    private static function number(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        $s = trim((string) $value);
        $negative = str_starts_with($s, '(') && str_ends_with($s, ')');
        // "1,234.56", "-1,234.56", "1,234.56 DR/CR"
        if (preg_match('/(?:dr|debit)\s*$/i', $s)) {
            $negative = true;
        }
        $clean = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $s));
        if ($clean === '' || ! is_numeric($clean)) {
            return null;
        }
        $n = (float) $clean;

        return $negative ? -abs($n) : $n;
    }
}
