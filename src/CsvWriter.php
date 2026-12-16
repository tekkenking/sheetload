<?php

namespace Tekkenking\Sheetload;

use DateTimeInterface;

/** A .csv file, one row at a time. */
class CsvWriter implements Writer
{
    /** @var resource */
    private $file;

    /** @param  list<string>  $headings */
    public function __construct(private readonly string $path, array $headings, private readonly string $separator = ',', private readonly bool $forExcel = true)
    {
        $this->file = fopen($path, 'w') ?: throw new SheetloadException('No temporary file can be made.');
        if ($forExcel) {
            fwrite($this->file, "\xEF\xBB\xBF");
        }
        $this->row($headings);
    }

    public function row(array $cells): void
    {
        if (fputcsv($this->file, array_map($this->text(...), $cells), $this->separator, '"', '', "\r\n") === false) {
            throw new SheetloadException('The disk is full: the file cannot be written.');
        }
    }

    public function finish(): string
    {
        if (! fclose($this->file)) {
            throw new SheetloadException('The disk is full: the file cannot be written.');
        }

        return $this->path;
    }

    private function text(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            is_float($value) => is_finite($value) ? json_encode($value) : '',
            is_int($value) => (string) $value,
            $value instanceof DateTimeInterface => $value->format($value->format('His') === '000000' ? 'Y-m-d' : 'Y-m-d H:i:s'),
            default => $this->safe(mb_scrub($value, 'UTF-8')),
        };
    }

    /** Excel would run a text that starts like a formula. */
    private function safe(string $text): string
    {
        return $this->forExcel && preg_match('/^\s*[=+\-@]/', $text) && ! is_numeric($text) ? "'".$text : $text;
    }
}
