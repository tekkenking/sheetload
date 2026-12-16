<?php

namespace Tekkenking\Sheetload;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Says what one kind of export holds. Extend it, give the query, and turn a record into the cells of a row. */
abstract class SheetExport
{
    public SheetDownload $download;

    /**
     * The records to write. They are read a block at a time in the order of their key, so the query has no order or
     * limit of its own. What it needs from the request, such as a month, comes in $this->download->options.
     */
    abstract public function query(): Builder;

    /** @return list<string> */
    abstract public function headings(): array;

    /**
     * The cells of one row, as many as there are headings, or null to pass the record over. The type decides what Excel
     * gets: a number is a number, a date object is a date, and a text stays a text, also "00123" and "=1+2".
     *
     * @return list<mixed>|null
     */
    abstract public function map(Model $record): ?array;

    /**
     * The headings of the columns whose texts are numbers. Laravel gives a decimal as the text "5000.50", which Excel does
     * not add up. "1,500" and "₦1,500.00" are cleaned. A text that is not clearly a number stops the export.
     *
     * @return list<string>
     */
    public function numbers(): array
    {
        return [];
    }

    /** Whether "1,500" in one of those columns stops the export instead of being cleaned. */
    public function strictNumbers(): bool
    {
        return false;
    }

    public function sheetName(): string
    {
        return 'Sheet1';
    }

    /** How Excel shows dates, in its own codes. */
    public function dateFormat(): string
    {
        return 'yyyy-mm-dd';
    }

    public function csvSeparator(): string
    {
        return ',';
    }

    /**
     * Whether a .csv file is made for people who open it in Excel: with a mark that says it is Unicode, and a ' before a
     * text that Excel would run as a formula. For a file that another program reads, say false.
     */
    public function csvForExcel(): bool
    {
        return true;
    }

    /** Called once when the file is ready. */
    public function done(): void
    {
    }

    /** Called when the export stops. The reason is in $this->download->failure. */
    public function failed(): void
    {
    }
}
