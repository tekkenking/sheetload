<?php

namespace Tekkenking\Sheetload;

/**
 * Says how one kind of sheet is loaded. Extend it, name the model, and turn a row into the model's columns.
 * For anything else than saving to one table, override save().
 */
abstract class SheetImport
{
    public SheetUpload $upload;

    /** The sheet being read, for map(), rules() and save(); in failed(), the one the file stopped on. Empty for a .csv file. */
    public string $sheetName = '';

    /** @return class-string<\Illuminate\Database\Eloquent\Model> */
    abstract public function model(): string;

    /**
     * The values to save for one row, or null to pass the row over. Throw any exception to stop the file at this row:
     * its message is what the person who sent the file is shown.
     *
     * @param  array<string, mixed>  $row  heading => value; "Customer Name" becomes "customer_name"
     * @return array<string, mixed>|null
     */
    abstract public function map(array $row): ?array;

    /**
     * The columns that together tell one record from another. The table must have a unique index on exactly these.
     * Empty: every row is added, repeated or not.
     *
     * @return list<string>
     */
    public function uniqueBy(): array
    {
        return [];
    }

    public function onDuplicate(): OnDuplicate
    {
        return OnDuplicate::Skip;
    }

    /**
     * What to do about rows with problems. Refuse and Skip check the whole file before anything is saved, so map() runs
     * twice for each row: it must not save anything itself. Only a SheetloadException or a validation error makes a
     * row bad; any other exception, and a database error behind any of them, stops the file.
     */
    public function onBadRow(): OnBadRow
    {
        return OnBadRow::Stop;
    }

    /** With OnBadRow::Skip: the percentage of bad rows above which nothing is loaded, e.g. 5. Null: no limit. */
    public function badRowLimit(): ?float
    {
        return null;
    }

    /** Headings every sheet must have, as in the sheet ("Customer Code") or in $row ("customer_code"). @return list<string> */
    public function requiredHeadings(): array
    {
        return [];
    }

    /**
     * Checks a block of mapped rows at once, so that a question to the database takes one query and not one for each row.
     *
     * @param  non-empty-array<int, array<string, mixed>>  $rows  row number in the sheet => values
     * @return array<int, string|array<string, string>> only the bad rows: row number => problem, or column => problem
     */
    public function checkRows(array $rows): array
    {
        return [];
    }

    /** Laravel validation rules for what map() returns. @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /** The row that holds the headings. */
    public function headingRow(): int
    {
        return 1;
    }

    /** What stands between the fields of a .csv file. Null: found out from the file. */
    public function csvSeparator(): ?string
    {
        return null;
    }

    /** The encoding of a .csv file that is not Unicode. */
    public function csvEncoding(): string
    {
        return 'Windows-1252';
    }

    /** Whether a sheet of the workbook is loaded. Not asked for a .csv file, which has none. */
    public function wantsSheet(string $name): bool
    {
        return true;
    }

    /**
     * Whether values in a column without a usable heading are passed over. They never reach map(), so a file that holds
     * one is stopped at its row unless this says true.
     */
    public function ignoresColumnsWithoutHeading(): bool
    {
        return false;
    }

    /**
     * Whether "1,500" is a problem where a number belongs. Otherwise it is cleaned and saved as 1500, and so are
     * "₦1,500.00" and "(1,500)".
     */
    public function strictNumbers(): bool
    {
        return false;
    }

    /**
     * Whether two columns with the same heading are taken, the second as "amount_2", the third as "amount_3". Unless this
     * says true, a sheet with values in both is refused: an import that only reads "amount" would lose the second.
     */
    public function allowsRepeatedHeadings(): bool
    {
        return false;
    }

    /**
     * With OnBadRow::Refuse or Skip: whether rows with the same uniqueBy() columns but other values are bad. Otherwise
     * one of them is kept, as onDuplicate() says, and the others are counted as repeated. Rows that are the same in
     * everything map() returns are repeated, not bad.
     */
    public function refusesConflictingRows(): bool
    {
        return false;
    }

    /**
     * Saves one block of mapped rows. It runs inside the transaction that also records the progress.
     *
     * @param  non-empty-array<int, array<string, mixed>>  $rows  row number in the sheet => values
     * @return array{added: int, repeated: int}
     */
    public function save(array $rows): array
    {
        return (new BulkSave($this))->save($rows);
    }

    /** Called once when the file is loaded. */
    public function done(): void
    {
    }

    /** Called when the file stops. The reason is in $this->upload->failure. */
    public function failed(): void
    {
    }
}
