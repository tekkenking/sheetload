<?php

namespace Tekkenking\Sheetload;

use Closure;
use Generator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use ReflectionMethod;
use Throwable;

/** Loads one uploaded file, block by block, from where it was left. */
class Loader
{
    public function load(SheetUpload $upload): void
    {
        if ($upload->attempts >= (int) config('sheetload.attempts')) {
            $this->fail($upload, null, null, 'Loading was cut short '.$upload->attempts.' times before anything more could be saved. The server may have run out of memory or been restarted.');

            return;
        }

        $upload->fill(['status' => SheetUpload::LOADING, 'attempts' => $upload->attempts + 1])->save();
        $import = $temporary = null;

        try {
            $import = $this->import($upload);
            (new BulkSave($import))->checkTable();

            [$path, $temporary] = $this->localFile($upload);
            $reader = FileType::from(pathinfo($upload->path, PATHINFO_EXTENSION))->reader($path, $import);

            if ($import->onBadRow() !== OnBadRow::Stop && $upload->checked_at === null) {
                $this->check($import, $reader);
                $import = $this->import($upload);      // afresh: what it remembers of a row must not meet that row again
            }
            $this->read(
                $import, $reader, (int) $upload->sheet, (int) $upload->row,
                fn (array $block, int $sheet, int $last, int $read) => $this->saveBlock($import, $block, $sheet, $last, $read),
                leaveOut: $import->onBadRow() === OnBadRow::Skip && $upload->rows_bad > 0 ? ProblemList::rowsOf($upload) : [],
            );

            $upload->fill(['status' => SheetUpload::DONE, 'finished_at' => now()])->save();
        } catch (Superseded) {
            return;      // another run has gone further with this file: it is that run's to finish
        } catch (Throwable $e) {
            if (! $this->isAboutTheFile($e)) {
                report($e);
            }
            $sheet = (string) $import?->sheetName;
            $this->fail($upload, $import, $e instanceof RowFailed ? $e->row : null, ($sheet === '' ? '' : 'Sheet "'.$sheet.'": ').$this->reason($e));

            return;
        } finally {
            if ($temporary) {
                @unlink($temporary);
            }
        }

        if (config('sheetload.delete_when_done')) {
            Storage::disk($upload->disk)->delete($upload->path);
        }
        $import->done();
    }

    /** Goes through the whole file and saves none of it: counts the rows, lists the bad ones, and says whether to go on. */
    private function check(SheetImport $import, Reader $reader): void
    {
        $upload = $import->upload;
        $upload->deleteProblems();
        $upload->fill(['status' => SheetUpload::CHECKING, 'rows_checked' => 0, 'rows_bad' => 0])->save();

        $list = new ProblemList((int) config('sheetload.problems_listed'));
        $this->read(
            $import, $reader, 0, 0,
            fn (array $block, int $sheet, int $last, int $read) => $this->checked($upload, ['rows_checked' => $upload->rows_checked + $read, 'rows_bad' => $list->rows]),
            fn (string $sheet, RowFailed $row) => $list->add($sheet, $row),
        );

        if ($list->rows > 0) {
            $list->keep($upload->disk, $path = dirname($upload->path).'/'.pathinfo($upload->path, PATHINFO_FILENAME).'-problems.csv');
            $this->checked($upload, ['problems' => $path]);
            $this->refuseIfTooBad($import, $list);
        }
        $this->checked($upload, ['status' => SheetUpload::LOADING, 'attempts' => 0, 'checked_at' => now()]);
    }

    /** Should another run have started on the file again, it is that run's to check. */
    private function checked(SheetUpload $upload, array $values): void
    {
        $mine = $upload->newQuery()->whereKey($upload->getKey())
            ->where(['status' => SheetUpload::CHECKING, 'attempts' => $upload->attempts, 'rows_checked' => $upload->rows_checked]);

        if ($mine->update($values) !== 1) {
            throw new Superseded();
        }
        $upload->refresh();
    }

    private function refuseIfTooBad(SheetImport $import, ProblemList $list): void
    {
        [$bad, $all] = [$list->rows, $import->upload->rows_checked];
        $limit = $import->onBadRow() === OnBadRow::Refuse ? 0 : $import->badRowLimit() ?? 100;

        // when not one row is good there is nothing to load, whatever the limit
        if ($bad < $all && $bad * 100 <= $limit * $all && $list->complete()) {
            return;
        }

        throw new RowFailed($list->first->row, number_format($bad).' of '.number_format($all).($all === 1 ? ' row' : ' rows').($bad === 1 ? ' has a problem' : ' have problems')
            .($limit > 0 && $bad * 100 > $limit * $all ? ', more than the '.$limit.'% allowed' : '')
            .($limit > 0 && $bad < $all && ! $list->complete() ? ', too many to list' : '')
            .($import->upload->rows_read > 0 ? '. Nothing more was loaded.' : '. Nothing was loaded.')
            .' The first is in row '.$list->first->row.($list->firstSheet === '' ? '' : ' of the sheet "'.$list->firstSheet.'"').': '.$list->first->getMessage());
    }

    /**
     * @param  Closure(array<int, array<string, mixed>>, int, int, int): void  $take  gets each block of good rows, the sheet, the last row and how many rows were read
     * @param  (Closure(string, RowFailed): void)|null  $aside  gets each bad row with the name of its sheet; null: the first one stops the file
     * @param  array<string, array<int, true>>  $leaveOut  sheet => the rows not to load
     */
    private function read(SheetImport $import, Reader $reader, int $sheetReached, int $rowReached, Closure $take, ?Closure $aside = null, array $leaveOut = []): void
    {
        $index = 0;

        foreach ($reader->sheets() as $name => $rows) {
            if ($index >= $sheetReached && ($name === '' || $import->wantsSheet($name))) {
                $import->sheetName = $name;
                $this->readSheet($import, $rows, $index, $index === $sheetReached ? $rowReached : 0, $take, $aside, $leaveOut[ProblemList::text($name)] ?? []);
                $import->sheetName = '';      // what goes wrong between two sheets is on neither
            }
            $index++;
        }
    }

    /**
     * @param  Generator<int, array<int, mixed>>  $rows
     * @param  array<int, true>  $leaveOut
     */
    private function readSheet(SheetImport $import, Generator $rows, int $sheet, int $reached, Closure $take, ?Closure $aside, array $leaveOut): void
    {
        $headings = $titles = $missing = [];
        $block = $bad = [];
        $keys = $aside && $import->uniqueBy() !== [] && $this->savesAsUsual($import) ? new BulkSave($import) : null;
        $read = 0;
        $last = 0;

        foreach ($rows as $number => $cells) {
            if ($number === $import->headingRow()) {
                $headings = $this->headings($titles = $cells);
                $missing = array_filter($import->requiredHeadings(), fn (string $heading) => ! in_array(Str::slug($heading, '_'), $headings, true));
            }
            if ($number <= max($reached, $import->headingRow()) || $this->blank($cells)) {
                continue;
            }
            if ($headings === []) {
                throw new SheetloadException('Row '.$import->headingRow().' of the sheet holds no headings.');
            }
            if ($missing !== []) {
                throw new SheetloadException(count($missing) === 1 ? 'The column "'.reset($missing).'" is missing.' : 'These columns are missing: "'.implode('", "', $missing).'".');
            }

            try {
                if (! isset($leaveOut[$number]) && ! $import->ignoresColumnsWithoutHeading()) {
                    $this->checkColumns(array_diff_key($cells, $headings), $titles, $number);
                }

                $row = [];
                foreach ($headings as $column => $heading) {
                    $row[$heading] = $cells[$column] ?? null;
                }

                $values = isset($leaveOut[$number]) ? null : $this->map($import, $row, $number);
                if ($values !== null) {
                    $keys?->checkKey($values, $number);
                    $block[$number] = $values;
                }
            } catch (RowFailed $e) {
                // a lost connection or a mistake in the import says nothing about the row: leaving it out would lose it
                if (! $aside || ! $this->isAboutTheFile($e)) {
                    throw $e;
                }
                $bad[$number] = $e;
            }
            $last = $number;

            if (++$read >= (int) config('sheetload.block')) {
                $take($this->goodRows($import, $block, $bad, $aside), $sheet, $last, $read);
                $block = $bad = [];
                $read = 0;
            }
        }

        if ($read > 0) {
            $take($this->goodRows($import, $block, $bad, $aside), $sheet, $last, $read);
        }
    }

    /**
     * The block after checkRows(). The bad rows are handed on in the order of the sheet.
     *
     * @param  array<int, RowFailed>  $bad
     */
    private function goodRows(SheetImport $import, array $block, array $bad, ?Closure $aside): array
    {
        $found = $block === [] ? [] : $import->checkRows($block);
        ksort($found);

        foreach ($found as $number => $problems) {
            if (! isset($block[$number])) {
                throw new LogicException($import::class.'::checkRows() speaks of row '.$number.', which it was not given. Its keys must be row numbers.');
            }

            $all = [];
            foreach ((array) $problems as $column => $problem) {
                $all[] = ['column' => is_int($column) ? '' : $column, 'value' => is_int($column) ? null : Arr::get($block[$number], $column), 'problem' => $problem];
            }
            if ($all === []) {
                continue;
            }

            $bad[$number] = new RowFailed($number, $all[0]['problem'], null, $all);
            unset($block[$number]);

            if (! $aside) {
                throw $bad[$number];
            }
        }

        ksort($bad);
        foreach ($bad as $row) {
            $aside($import->sheetName, $row);
        }

        return $block;
    }

    /** An import with its own save() may fill in the columns of uniqueBy() there. */
    private function savesAsUsual(SheetImport $import): bool
    {
        return (new ReflectionMethod($import, 'save'))->getDeclaringClass()->getName() === SheetImport::class;
    }

    private function map(SheetImport $import, array $row, int $number): ?array
    {
        try {
            $values = $import->map($row);

            if ($values !== null && ($rules = $import->rules()) !== []) {
                Validator::make($values, $rules)->validate();
            }

            return $values;
        } catch (Throwable $e) {
            $problems = [];
            foreach ($e instanceof ValidationException ? $e->errors() : [] as $column => $messages) {
                foreach ($messages as $problem) {
                    $problems[] = ['column' => $column, 'value' => Arr::get($e->validator->getData(), $column), 'problem' => $problem];
                }
            }

            throw new RowFailed($number, $e->getMessage(), $e, $problems);
        }
    }

    /** The rows and the place reached are saved together or not at all. */
    private function saveBlock(SheetImport $import, array $block, int $sheet, int $last, int $read): void
    {
        $upload = $import->upload;

        $upload->getConnection()->transaction(function () use ($import, $upload, $block, $sheet, $last, $read) {
            // should the lock ever be lost with its connection, a second run is found out here, before it saves
            $now = $upload->newQuery()->whereKey($upload->getKey())->lockForUpdate()->first();
            if (! $now || $now->status !== SheetUpload::LOADING || [$now->sheet, $now->row] !== [$upload->sheet, $upload->row]) {
                throw new Superseded();
            }

            $saved = $block === [] ? ['added' => 0, 'repeated' => 0] : $import->save($block);

            $upload->newQuery()->whereKey($upload->getKey())->update([
                'sheet' => $sheet, 'row' => $last, 'attempts' => 0,
                'rows_read' => $now->rows_read + $read,
                'rows_added' => $now->rows_added + $saved['added'],
                'rows_repeated' => $now->rows_repeated + $saved['repeated'],
            ]);
        });

        $upload->refresh();
    }

    /** @return array<int, string> column => heading */
    private function headings(array $cells): array
    {
        $headings = [];
        foreach ($cells as $column => $value) {
            $heading = Str::slug((string) $value, '_');
            if ($heading === '') {
                continue;
            }
            // two columns under one heading: price, price_2
            for ($name = $heading, $n = 2; in_array($name, $headings, true); $n++) {
                $name = $heading.'_'.$n;
            }
            $headings[$column] = $name;
        }

        return $headings;
    }

    /** A value the import would never be given, such as an amount, must not be lost without a word. */
    private function checkColumns(array $cells, array $titles, int $number): void
    {
        foreach ($cells as $column => $value) {
            if ($this->blank([$value])) {
                continue;
            }

            $title = $titles[$column] ?? null;

            $why = 'Column '.$this->letters($column).' holds a value but '.($this->blank([$title])
                ? 'has no heading.'
                : 'its heading "'.Str::limit((string) $title, 50).'" cannot be used. Give it a name in plain letters or numbers.');

            throw new RowFailed($number, $why, null, [['column' => $this->letters($column), 'value' => $value, 'problem' => $why]]);
        }
    }

    /** Column 28 is "AB". */
    private function letters(int $column): string
    {
        for ($letters = ''; $column > 0; $column = intdiv($column - 1, 26)) {
            $letters = chr(65 + ($column - 1) % 26).$letters;
        }

        return $letters;
    }

    private function blank(array $cells): bool
    {
        foreach ($cells as $value) {
            if ($value !== null && (! is_string($value) || Str::trim($value) !== '')) {      // no-break spaces are spaces too
                return false;
            }
        }

        return true;
    }

    private function import(SheetUpload $upload): SheetImport
    {
        if (! is_subclass_of($upload->import, SheetImport::class)) {
            throw new SheetloadException('"'.$upload->import.'" is not an import of this application.');
        }

        $import = app($upload->import);
        $import->upload = $upload;

        if ((new ($import->model()))->getConnection() !== $upload->getConnection()) {
            throw new SheetloadException('The model of '.$upload->import.' uses another database connection than sheet_uploads (see config/sheetload.php).');
        }

        return $import;
    }

    /** @return array{string, string|null} the file to read, and the temporary copy to take away afterwards */
    private function localFile(SheetUpload $upload): array
    {
        $disk = Storage::disk($upload->disk);

        if (config('filesystems.disks.'.$upload->disk.'.driver') === 'local') {
            return [$disk->path($upload->path), null];
        }

        $copy = tempnam(sys_get_temp_dir(), 'sheetload');
        $from = $disk->readStream($upload->path) ?: throw new SheetloadException('The uploaded file is no longer there.');
        $to = fopen($copy, 'w');
        stream_copy_to_stream($from, $to);
        fclose($to);

        return [$copy, $copy];
    }

    private function fail(SheetUpload $upload, ?SheetImport $import, ?int $row, string $why): void
    {
        $upload->refresh()->fill(['status' => SheetUpload::FAILED, 'failed_row' => $row, 'failure' => Str::limit($why, 1000)])->save();
        $import?->failed();
    }

    /** Something wrong in the file is for the person who sent it; anything else belongs in the log. */
    private function isAboutTheFile(Throwable $e): bool
    {
        $cause = $e instanceof RowFailed ? $e->getPrevious() ?? $e : $e;

        return $cause instanceof SheetloadException || $cause instanceof ValidationException;
    }

    /** A database error carries the whole statement, with a thousand rows of other people's data in it. */
    private function reason(Throwable $e): string
    {
        return $e instanceof QueryException ? 'The database refused a block of rows: '.$e->getPrevious()?->getMessage() : $e->getMessage();
    }
}
