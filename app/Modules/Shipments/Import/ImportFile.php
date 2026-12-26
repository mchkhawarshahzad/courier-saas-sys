<?php

namespace App\Modules\Shipments\Import;

use App\Core\Exceptions\DomainRuleViolation;
use DateTimeInterface;
use Generator;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/** Reads CSV and Excel files row by row, so a large file does not fill the memory. */
class ImportFile
{
    public const MAX_ROWS = 50000;

    /** @return Generator<int, array<string, string>> row number in the file => values by column name */
    public static function rows(string $path, bool $isExcel, bool $hasMerchant): Generator
    {
        $headers = null;

        foreach (self::table($path, $isExcel) as $number => $cells) {
            if ($headers === null) {
                $headers = array_map(ImportColumns::header(...), $cells);

                if ($missing = ImportColumns::missing($headers, $hasMerchant)) {
                    throw new DomainRuleViolation(__('These columns are missing: :columns.', ['columns' => implode(', ', $missing)]));
                }

                continue;
            }

            $values = [];

            foreach ($headers as $i => $header) {
                if (isset(ImportColumns::COLUMNS[$header]) && ($cells[$i] ?? '') !== '') {
                    $values[$header] = $cells[$i];
                }
            }

            yield $number => $values;
        }
    }

    /** @return Generator<int, list<string>> row number in the file => cells of every row that is not empty, the headings first */
    public static function table(string $path, bool $isExcel): Generator
    {
        $reader = $isExcel ? new XlsxReader : self::csv($path);

        try {
            $reader->open($path);
        } catch (Throwable) {
            throw new DomainRuleViolation(__('The file could not be opened. Save it again as CSV or Excel (.xlsx).'));
        }

        try {
            $count = -1;

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $number => $row) {
                    $cells = array_map(self::text(...), $row->toArray());

                    if (implode('', $cells) === '') {
                        continue;
                    }

                    if (++$count > self::MAX_ROWS) {
                        throw new DomainRuleViolation(__('A file can have up to :count rows. Split it into several files.', ['count' => number_format(self::MAX_ROWS)]));
                    }

                    yield (int) $number => $cells;
                }

                break; // Only the first sheet.
            }

            if ($count < 1) {
                throw new DomainRuleViolation(__('The file has no rows under its headings.'));
            }
        } finally {
            $reader->close();
        }
    }

    private static function csv(string $path): CsvReader
    {
        $options = new CsvOptions;
        $start = (string) file_get_contents($path, length: 65536);
        $line = strtok($start, "\r\n") ?: '';
        $counts = array_map(fn ($d) => substr_count($line, $d), [',' => ',', ';' => ';', "\t" => "\t"]);
        arsort($counts);
        $options->FIELD_DELIMITER = (string) array_key_first($counts);
        // Older Excel versions save CSV in the Windows character set. The last bytes are ignored: they may be half a character.
        $options->ENCODING = mb_check_encoding(mb_strcut($start, 0, max(0, strlen($start) - 4), 'UTF-8'), 'UTF-8') ? 'UTF-8' : 'Windows-1252';

        return new CsvReader($options);
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_bool($value) => $value ? 'yes' : 'no',
            // Excel keeps every number as a float; long phone numbers must not turn into 9.2E+11.
            is_float($value) => floor($value) === $value ? number_format($value, 0, '', '') : rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.'),
            default => trim((string) $value),
        };
    }
}
