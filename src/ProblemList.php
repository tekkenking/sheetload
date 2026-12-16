<?php

namespace Tekkenking\Sheetload;

use DateTimeInterface;
use Generator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** The rows with problems, written to a .csv file as they are found, so their number does not matter to the memory. */
class ProblemList
{
    /** Rows with problems, listed or not. */
    public int $rows = 0;

    public ?RowFailed $first = null;

    public string $firstSheet = '';

    /** @var array{int, int} where the first one is: sheet (from 0) and row */
    private array $firstAt = [PHP_INT_MAX, 0];

    /** @var array{string, string}|null sheet and row of the last line copied */
    private ?array $copied = null;

    private int $lines = 0;

    /** @var resource a temporary file that goes when it is closed */
    private $file;

    public function __construct(private readonly int $most)
    {
        $this->file = tmpfile() ?: throw new SheetloadException('No temporary file can be made.');
        fwrite($this->file, "\xEF\xBB\xBF");      // tells Excel the text is Unicode
        $this->write(['Sheet', 'Row', 'Column', 'Value', 'Problem']);
    }

    /** @param  int  $index  the place of the sheet in the file, from 0 */
    public function add(string $sheet, RowFailed $row, int $index = 0): void
    {
        $this->rows++;
        if ([$index, $row->row] < $this->firstAt) {
            [$this->first, $this->firstSheet, $this->firstAt] = [$row, $sheet, [$index, $row->row]];
        }

        foreach ($row->problems as ['column' => $column, 'value' => $value, 'problem' => $problem]) {
            if ($this->lines === $this->most) {
                $this->write(['', '', '', '', 'There are more problems. Only the first '.number_format($this->most).' are listed.']);
            }
            if ($this->lines++ < $this->most) {
                $this->write([self::text($sheet), $row->row, self::text($column), self::text($value), self::text($problem)]);
            }
        }
    }

    /** A line of an earlier list. The lines of one row stand together. @param list<string> $fields */
    public function copy(array $fields, int $index): void
    {
        if ($this->copied !== [$fields[0], $fields[1]]) {
            $this->copied = [$fields[0], $fields[1]];
            $this->rows++;
            if ([$index, (int) $fields[1]] < $this->firstAt) {
                [$this->first, $this->firstSheet, $this->firstAt] = [new RowFailed((int) $fields[1], $fields[4]), $fields[0], [$index, (int) $fields[1]]];
            }
        }
        if ($this->lines++ < $this->most) {
            $this->write($fields);
        }
    }

    /** Whether every problem is on the list: rows are only left out when the person can see which. */
    public function complete(): bool
    {
        return $this->lines <= $this->most;
    }

    /** @return array<string, array<int, true>> the rows on the list kept for a file: sheet => row => true */
    public static function rowsOf(SheetUpload $upload): array
    {
        $rows = [];
        foreach (self::linesOf($upload) as $fields) {
            $rows[$fields[0]][(int) $fields[1]] = true;
        }

        if (array_sum(array_map(count(...), $rows)) !== $upload->rows_bad) {
            throw new SheetloadException('The list of problems is no longer there or was changed. Try the file again.');
        }

        return $rows;
    }

    /** @return Generator<int, array{string, string, string, string, string}> the lines of the list kept for a file; none when it is gone */
    public static function linesOf(SheetUpload $upload): Generator
    {
        $file = $upload->problems === null ? null : Storage::disk($upload->disk)->readStream($upload->problems);
        if (! $file) {
            return;
        }

        fgetcsv($file, escape: '');      // the headings
        while (($fields = fgetcsv($file, escape: '')) !== false) {
            yield array_pad($fields, 5, '');
        }
        fclose($file);
    }

    public function keep(string $disk, string $path): void
    {
        rewind($this->file);

        if (! Storage::disk($disk)->put($path, $this->file)) {
            throw new SheetloadException('The list of problems could not be kept on the server.');
        }
    }

    private function write(array $fields): void
    {
        if (! fputcsv($this->file, $fields, escape: '')) {
            throw new SheetloadException('The disk is full: the list of problems cannot be written.');
        }
    }

    public static function text(mixed $value): string
    {
        $text = Str::limit(match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            $value === null, is_scalar($value) => (string) $value,
            default => (string) json_encode($value),
        }, 500);

        // Excel would run a text that starts like a formula
        return preg_match('/^\s*[=+\-@]/', $text) && ! is_numeric($text) ? "'".$text : $text;
    }
}
