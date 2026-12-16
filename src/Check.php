<?php

namespace Tekkenking\Sheetload;

/** One check of a file: the list it makes, and what an earlier run has already settled when the file is tried again. */
class Check
{
    public readonly ProblemList $list;

    private ?Conflicts $conflicts;

    /** @var array<string, array<int, true>> sheet => the rows an earlier run left out */
    private array $leftOut = [];

    private readonly int $sheetReached;

    private readonly int $rowReached;

    /** @param  array<int, string>  $sheets  the names of the sheets, as far as they are known; all of them when a part of the file is saved */
    public function __construct(private readonly SheetImport $import, public array $sheets = [])
    {
        $this->list = new ProblemList((int) config('sheetload.problems_listed'));
        $this->conflicts = $import->refusesConflictingRows() ? new Conflicts($import) : null;
        [$this->sheetReached, $this->rowReached] = [$import->upload->sheet, $import->upload->row];
        $this->leftOut = $this->goOnWithList($import->upload);
    }

    /**
     * Whether an earlier run went past the row. It was saved then, or left out with its name on the list, and nothing
     * found now changes that. The import meets it all the same, in case it remembers rows to compare later ones with.
     */
    public function isSettled(int $sheet, int $row): bool
    {
        return $sheet < $this->sheetReached || ($sheet === $this->sheetReached && $row <= $this->rowReached);
    }

    public function wasSaved(int $sheet, int $row): bool
    {
        return $this->isSettled($sheet, $row) && ! isset($this->leftOut[ProblemList::text($this->sheets[$sheet])][$row]);
    }

    /** A row to compare with others that speak of the same record. */
    public function compare(array $values, int $sheet, int $row, bool $saved = false): void
    {
        $this->conflicts?->add($values, $sheet, $row, $saved);
    }

    public function bad(int $sheet, RowFailed $row): void
    {
        $this->list->add($this->sheets[$sheet], $row, $sheet);
    }

    /** Puts the rows that disagree on the list, once all rows are known. */
    public function finish(): void
    {
        $most = (int) config('sheetload.problems_listed') + 1;      // one too many tells the list that it is full
        [$rows, $count] = $this->conflicts?->find($most) ?? [[], 0];
        $columns = implode(', ', $this->import->uniqueBy());

        foreach ($rows as [$sheet, $row, $otherSheet, $otherRow]) {
            $why = 'Row '.$otherRow.($otherSheet === $sheet ? '' : ' of the sheet "'.$this->sheets[$otherSheet].'"').' has the same '.$columns.' but other values.';
            $this->bad($sheet, new RowFailed($row, $why, null, [['column' => $columns, 'value' => null, 'problem' => $why]]));
        }
        $this->list->rows += $count - count($rows);
    }

    /** @return array<string, array<int, true>> */
    private function goOnWithList(SheetUpload $upload): array
    {
        if (($this->sheetReached === 0 && $this->rowReached === 0) || $upload->rows_bad === 0) {
            return [];
        }

        $leftOut = $rows = [];
        $whole = true;
        $order = array_flip(array_map(ProblemList::text(...), $this->sheets));

        foreach (ProblemList::linesOf($upload) as $fields) {
            if ($fields[1] === '') {      // "There are more problems." They were all found after the rows left out.
                $whole = false;

                continue;
            }
            $rows[$fields[0]][(int) $fields[1]] = true;
            if ($this->isSettled($order[$fields[0]] ?? 0, (int) $fields[1])) {
                $this->list->copy($fields, $order[$fields[0]] ?? 0);
                $leftOut[$fields[0]][(int) $fields[1]] = true;
            }
        }

        if (($whole && array_sum(array_map(count(...), $rows)) !== $upload->rows_bad) || ! $this->list->complete()) {
            throw new SheetloadException('A part of this file was saved before, and the list that says which rows were left out then is no longer there. It cannot go on.');
        }

        return $leftOut;
    }
}
