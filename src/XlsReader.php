<?php

namespace Tekkenking\Sheetload;

use Generator;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Throwable;

/**
 * The rows of an old Excel file (.xls), through phpoffice/phpspreadsheet. The format cannot be walked through row by
 * row: the library goes over the whole file, so it is asked for a part of the rows at a time. A sheet holds 65,536 rows
 * at most, which keeps both the memory and the number of times within reason.
 */
class XlsReader implements Reader
{
    private const PART = 5000;

    public function __construct(private readonly string $path)
    {
    }

    public function sheets(): Generator
    {
        try {
            $sheets = (new Xls())->listWorksheetInfo($this->path);
        } catch (Throwable $e) {
            throw $this->unreadable($e);
        }

        foreach ($sheets as $sheet) {
            yield $sheet['worksheetName'] => $this->rows($sheet['worksheetName'], (int) $sheet['totalRows']);
        }
    }

    /** @return Generator<int, array<int, mixed>> */
    private function rows(string $name, int $total): Generator
    {
        for ($from = 1; $from <= $total; $from += self::PART) {
            foreach ($this->part($name, $from, min($total, $from + self::PART - 1)) as $number => $cells) {
                yield $number => $cells;
            }
        }
    }

    /** @return array<int, array<int, mixed>> */
    private function part(string $name, int $from, int $to): array
    {
        $reader = new Xls();
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([$name]);
        $reader->setReadFilter(new class($from, $to) implements IReadFilter
        {
            public function __construct(private readonly int $from, private readonly int $to)
            {
            }

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row >= $this->from && $row <= $this->to;
            }
        });

        // the library says how the file counts its days in a setting the whole application shares
        $calendar = Date::getExcelCalendar();
        Date::setExcelCalendar(Date::CALENDAR_WINDOWS_1900);
        try {
            $book = $reader->load($this->path);
            $from1904 = Date::getExcelCalendar() === Date::CALENDAR_MAC_1904;
        } catch (Throwable $e) {
            throw $this->unreadable($e);
        } finally {
            Date::setExcelCalendar($calendar);
        }
        if ($from1904) {
            throw new SheetloadException(self::FROM_1904);
        }

        $sheet = $book->getSheetByName($name) ?? $book->getActiveSheet();
        $rows = [];
        foreach ($sheet->getCoordinates() as $at) {
            [$column, $row] = Coordinate::indexesFromString($at);
            $rows[$row][$column] = $this->value($sheet->getCell($at));
        }
        ksort($rows);
        $book->disconnectWorksheets();

        return $rows;
    }

    private function value(Cell $cell): mixed
    {
        $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();

        return match (true) {
            $value instanceof RichText => $value->getPlainText(),
            // the format keeps every number as a fraction; a code of 1001 is not 1001.0
            is_float($value) && floor($value) === $value && abs($value) < 1e15 => (int) $value,
            default => $value,
        };
    }

    private function unreadable(Throwable $e): SheetloadException
    {
        return new SheetloadException('The old Excel file (.xls) cannot be read: it is damaged or protected by a password. Save it as .xlsx and send it again.', 0, $e);
    }
}
