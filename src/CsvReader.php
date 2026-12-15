<?php

namespace Tekkenking\Sheetload;

use Generator;

/**
 * The rows of a .csv file, one at a time. Every value is text, as typed: codes keep their leading zeros. An empty
 * field is null. Rows are counted as Excel shows them, so a field with line breaks in it is still one row.
 */
class CsvReader implements Reader
{
    private const SEPARATORS = [',', ';', "\t", '|'];

    /** The longest row believed. Beyond it, a quotation mark was opened and never closed. */
    private const LONGEST_ROW = 1 << 20;

    private string $eol = "\n";

    /** @param  string  $encoding  of text that is not Unicode */
    public function __construct(private readonly string $path, private ?string $separator = null, private readonly string $encoding = 'Windows-1252')
    {
    }

    public function sheets(): Generator
    {
        yield '' => $this->rows();
    }

    /** @return Generator<int, array<int, string|null>> */
    private function rows(): Generator
    {
        $stream = $this->open();

        try {
            $number = 0;
            while (($record = $this->record($stream, $number + 1)) !== null) {
                // "sep=;" on the first line is a word to Excel, not a row
                if ($number === 0 && preg_match('/^sep=(.)$/i', $record)) {
                    continue;
                }

                $cells = [];
                foreach (str_getcsv($record, $this->separator, '"', '') as $i => $value) {
                    $cells[$i + 1] = $value === null || $value === '' ? null : $this->unicode($value);
                }
                yield ++$number => $cells;
            }
        } finally {
            fclose($stream);
        }
    }

    /** @return resource at the first row, giving an ASCII-compatible text */
    private function open()
    {
        $stream = @fopen($this->path, 'r') ?: throw new SheetloadException('The uploaded file is no longer there.');
        $start = (string) fread($stream, 4);

        [$skip, $from] = match (true) {
            str_starts_with($start, "\xEF\xBB\xBF") => [3, null],
            str_starts_with($start, "\xFF\xFE") => [2, 'UTF-16LE'],
            str_starts_with($start, "\xFE\xFF") => [2, 'UTF-16BE'],
            default => [0, null],
        };

        $begin = function () use ($stream, $skip, $from) {
            fseek($stream, $skip);

            return $from ? stream_filter_append($stream, "convert.iconv.$from/UTF-8", STREAM_FILTER_READ) : null;
        };

        $filter = $begin();
        $sample = '';
        while (strlen($sample) < 65536 && ! feof($stream)) {
            $sample .= fread($stream, 65536);
        }
        $this->eol = str_contains($sample, "\n") || ! str_contains($sample, "\r") ? "\n" : "\r";
        $this->separator ??= $this->guess($sample);

        if ($filter) {      // a filter keeps what it read ahead: start afresh
            fclose($stream);
            $stream = fopen($this->path, 'r');
            fseek($stream, $skip);
            stream_filter_append($stream, "convert.iconv.$from/UTF-8", STREAM_FILTER_READ);
        } else {
            fseek($stream, $skip);
        }

        return $stream;
    }

    /** One record, which is more than one line where a quoted field holds line breaks. Null at the end. */
    private function record($stream, int $number): ?string
    {
        $record = '';
        $open = false;

        do {
            $line = $this->eol === "\n" ? fgets($stream, self::LONGEST_ROW) : stream_get_line($stream, self::LONGEST_ROW, $this->eol);

            if ($line === false) {
                if ($open) {
                    $this->neverClosed($number);
                }

                return null;
            }

            $open = $this->endsInQuotes($line, $open);
            $record .= $open && $this->eol === "\r" ? $line."\n" : $line;

            if (strlen($record) >= self::LONGEST_ROW - 1) {
                $this->neverClosed($number);
            }
        } while ($open);

        return rtrim($record, "\r\n");
    }

    private function neverClosed(int $number): never
    {
        throw new RowFailed($number, 'A quotation mark (") opens a field that starts in this row and is never closed, so the rows after it cannot be told apart.');
    }

    /** Whether a quoted field is still open after the line. Only a quotation mark at the start of a field opens one. */
    private function endsInQuotes(string $line, bool $open): bool
    {
        if (! str_contains($line, '"')) {
            return $open;
        }

        $at = 0;
        $length = strlen($line);

        while (true) {
            if (! $open) {
                $at += strspn($line, $this->separator === "\t" ? ' ' : " \t", $at);
                if ($at < $length && $line[$at] === '"') {
                    $open = true;
                    $at++;
                } else {
                    $next = strpos($line, $this->separator, min($at, $length));
                    if ($next === false) {
                        return false;
                    }
                    $at = $next + 1;

                    continue;
                }
            }

            $close = strpos($line, '"', min($at, $length));
            if ($close === false) {
                return true;
            }
            if (($line[$close + 1] ?? '') === '"') {      // "" is a quotation mark inside the field
                $at = $close + 2;

                continue;
            }

            $open = false;
            $next = strpos($line, $this->separator, $close + 1);
            if ($next === false) {
                return false;
            }
            $at = $next + 1;
        }
    }

    /** The separator that splits the first rows into the most columns. */
    private function guess(string $sample): string
    {
        if (preg_match('/^sep=(.)\s*[\r\n]/i', $sample, $m)) {
            return $m[1];
        }

        $lines = array_slice(array_filter(preg_split('/\r\n|\r|\n/', $sample), fn (string $line) => trim($line) !== ''), 0, 20);
        $best = ',';
        $most = 1;

        foreach (self::SEPARATORS as $separator) {
            $counts = array_map(fn (string $line) => count(str_getcsv($line, $separator, '"', '')), $lines);
            sort($counts);
            $usual = $counts[intdiv(count($counts), 2)] ?? 1;      // the middle one: a title or a stray comma does not decide
            if ($usual > $most) {
                [$best, $most] = [$separator, $usual];
            }
        }

        return $best;
    }

    private function unicode(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', $this->encoding);
    }
}
