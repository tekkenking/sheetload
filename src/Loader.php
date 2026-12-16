<?php

namespace Tekkenking\Sheetload;

use Closure;
use Generator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use ReflectionMethod;
use Stringable;
use Tekkenking\Sheetload\Events\BlockSaved;
use Tekkenking\Sheetload\Events\FileChecked;
use Tekkenking\Sheetload\Events\FileFailed;
use Tekkenking\Sheetload\Events\FileLoaded;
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
            if ($import->refusesConflictingRows() && ($import->onBadRow() === OnBadRow::Stop || $import->uniqueBy() === [])) {
                throw new LogicException($import::class.'::refusesConflictingRows() needs uniqueBy(), and onBadRow() to be OnBadRow::Refuse or OnBadRow::Skip.');
            }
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
            $this->fail($upload, $import, $e instanceof RowFailed ? $e->row : null, ($sheet === '' ? '' : 'Sheet "'.$sheet.'": ').Reason::of($e));

            return;
        } finally {
            if ($temporary) {
                @unlink($temporary);
            }
        }

        if (config('sheetload.delete_when_done')) {
            Storage::disk($upload->disk)->delete($upload->path);
        }
        Tell::event(new FileLoaded($upload));
        Tell::safely(fn () => $import->done());
    }

    /** Goes through the whole file and saves none of it: counts the rows, lists the bad ones, and says whether to go on. */
    private function check(SheetImport $import, Reader $reader): void
    {
        $upload = $import->upload;
        // when a part is saved, the old list says which rows of it were left out: it stays until the new one is there
        $afresh = $upload->sheet === 0 && $upload->row === 0;
        $check = new Check($import, $afresh ? [] : array_keys(iterator_to_array($reader->sheets())));
        $list = $check->list;
        if ($afresh) {
            $upload->deleteProblems();
        }
        $upload->fill(['status' => SheetUpload::CHECKING, 'rows_checked' => 0] + ($afresh ? ['rows_bad' => 0] : []))->save();

        $this->read(
            $import, $reader, 0, 0,
            function (array $block, int $sheet, int $last, int $read) use ($upload, $check, $afresh) {
                foreach ($block as $number => $values) {
                    if (! $check->isSettled($sheet, $number)) {
                        $check->compare($values, $sheet, $number);
                    }
                }
                $this->checked($upload, ['rows_checked' => $upload->rows_checked + $read] + ($afresh ? ['rows_bad' => $check->list->rows] : []));
            },
            $check,
        );
        $check->finish();

        $this->keepList($upload, $list);
        Tell::event(new FileChecked($upload));
        if ($list->rows > 0) {
            $this->refuseIfTooBad($import, $list);
        }
        $this->checked($upload, ['status' => SheetUpload::LOADING, 'attempts' => 0, 'checked_at' => now()]);
    }

    /** The new list takes the place of the old one, which is only deleted afterwards. */
    private function keepList(SheetUpload $upload, ProblemList $list): void
    {
        $name = dirname($upload->path).'/'.pathinfo($upload->path, PATHINFO_FILENAME).'-problems';
        $names = [$name.'.csv', $name.'-2.csv'];
        $path = $list->rows === 0 ? null : ($upload->problems === $names[0] ? $names[1] : $names[0]);

        if ($path !== null) {
            $list->keep($upload->disk, $path);
        }
        if ([$path, $list->rows] !== [$upload->problems, $upload->rows_bad]) {
            $this->checked($upload, ['problems' => $path, 'rows_bad' => $list->rows]);
        }
        foreach (array_diff($names, [$path]) as $old) {
            if (Storage::disk($upload->disk)->exists($old)) {
                Storage::disk($upload->disk)->delete($old);
            }
        }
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
     * @param  Check|null  $check  gets each bad row; null: the first one stops the file
     * @param  array<string, array<int, true>>  $leaveOut  sheet => the rows not to load
     */
    private function read(SheetImport $import, Reader $reader, int $sheetReached, int $rowReached, Closure $take, ?Check $check = null, array $leaveOut = []): void
    {
        $index = 0;
        $names = [];
        $wanted = $filled = $sheetReached > 0;

        foreach ($reader->sheets() as $name => $rows) {
            if ($index >= $sheetReached && ($name === '' || $import->wantsSheet($name))) {
                $import->sheetName = $name;
                if ($check) {
                    $check->sheets[$index] = $name;
                }
                $wanted = true;
                $filled = $this->readSheet($import, $rows, $index, $index === $sheetReached ? $rowReached : 0, $take, $check, $leaveOut[ProblemList::text($name)] ?? []) || $filled;
                $import->sheetName = '';      // what goes wrong between two sheets is on neither
            }
            $names[] = $name;
            $index++;
        }

        if (! $wanted) {
            throw new SheetloadException('None of the sheets in this file is one to load: "'.Str::limit(implode('", "', $names), 500).'".');
        }
        if (! $filled) {
            throw new SheetloadException('The file has no rows to load: there is nothing under its headings.');
        }
    }

    /**
     * @param  Generator<int, array<int, mixed>>  $rows
     * @param  array<int, true>  $leaveOut
     * @return bool whether the sheet holds any row under its headings
     */
    private function readSheet(SheetImport $import, Generator $rows, int $sheet, int $reached, Closure $take, ?Check $check, array $leaveOut): bool
    {
        $headings = $titles = $repeats = [];
        $block = $bad = [];
        $filled = false;
        $numbers = null;
        $keys = $check && $import->uniqueBy() !== [] && $this->savesAsUsual($import) ? new BulkSave($import) : null;
        $read = 0;
        $last = 0;

        foreach ($rows as $number => $cells) {
            if ($number === $import->headingRow()) {
                [$headings, $repeats] = $this->headings($import, $titles = $cells);
                if (! $this->blank($cells)) {
                    $this->checkHeadings($import, $headings);
                }
            }
            if ($number <= $import->headingRow() || $this->blank($cells)) {
                continue;
            }
            $filled = true;
            if ($number <= $reached) {
                continue;
            }
            if ($headings === []) {
                throw new SheetloadException('Row '.$import->headingRow().' of the sheet holds no headings.');
            }
            foreach ($repeats as $column => $first) {
                if (! $this->blank([$cells[$column] ?? null])) {
                    throw new RowFailed($number, 'Columns '.Column::letters($first).' and '.Column::letters($column).' have the same heading, "'
                        .Str::limit(Str::trim((string) $titles[$first]), 50).'". Give one of them another name, or clear the column that is not needed.');
                }
            }

            $values = null;
            $saved = $check && $check->wasSaved($sheet, $number);
            try {
                if (! isset($leaveOut[$number])) {
                    $this->checkCells($import, $cells, $headings, $titles, $number);

                    $row = [];
                    foreach ($headings as $column => $heading) {
                        $row[$heading] = $cells[$column] ?? null;
                    }

                    $values = $this->map($import, $row, $number);
                }
                if ($values !== null) {
                    $rules = $this->rules($import, $number);
                    $values = $this->cleanNumbers($values, $numbers ??= $this->numbers($import, $rules), $import->strictNumbers(), $number);
                    if ($saved) {
                        $check->compare($values, $sheet, $number, saved: true);
                    }
                    $this->validate($values, $rules, $number);
                    $keys?->checkKey($values, $number);
                }
            } catch (RowFailed $e) {
                // a lost connection or a mistake in the import says nothing about the row: leaving it out would lose it
                if (! $check || ! $this->isAboutTheFile($e)) {
                    throw $e;
                }
                if (! $check->isSettled($sheet, $number)) {
                    $bad[$number] = $e;
                }
                if (! $saved) {
                    $values = null;
                }
            }
            if ($values !== null) {
                $block[$number] = $values;
            }
            $last = $number;

            if (++$read >= (int) config('sheetload.block')) {
                $take($this->goodRows($import, $block, $bad, $sheet, $check), $sheet, $last, $read);
                $block = $bad = [];
                $read = 0;
            }
        }

        if ($read > 0) {
            $take($this->goodRows($import, $block, $bad, $sheet, $check), $sheet, $last, $read);
        }

        return $filled;
    }

    /** @param  array<int, string>  $headings */
    private function checkHeadings(SheetImport $import, array $headings): void
    {
        $missing = array_filter($import->requiredHeadings(), fn (string $heading) => ! in_array(Str::slug($heading, '_'), $headings, true));

        if ($missing !== []) {
            throw new SheetloadException(count($missing) === 1 ? 'The column "'.reset($missing).'" is missing.' : 'These columns are missing: "'.implode('", "', $missing).'".');
        }
    }

    /**
     * The block after checkRows(). The bad rows are handed on in the order of the sheet.
     *
     * @param  array<int, RowFailed>  $bad
     */
    private function goodRows(SheetImport $import, array $block, array $bad, int $sheet, ?Check $check): array
    {
        $found = $block === [] ? [] : $import->checkRows($block);
        ksort($found);

        foreach ($found as $number => $problems) {
            if (! isset($block[$number])) {
                throw new LogicException($import::class.'::checkRows() speaks of row '.$number.', which it was not given. Its keys must be row numbers.');
            }

            if ($check?->isSettled($sheet, $number)) {
                continue;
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

            if (! $check) {
                throw $bad[$number];
            }
        }

        ksort($bad);
        foreach ($bad as $row) {
            $check->bad($sheet, $row);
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
            return $import->map($row);
        } catch (Throwable $e) {
            throw $this->rowFailed($number, $e);
        }
    }

    private function rules(SheetImport $import, int $number): array
    {
        try {
            return $import->rules();
        } catch (Throwable $e) {
            throw $this->rowFailed($number, $e);
        }
    }

    /** @return list<string> the columns that hold numbers, as the table or a rule says */
    private function numbers(SheetImport $import, array $rules): array
    {
        $model = new ($import->model());
        $columns = [];

        foreach ($model->getConnection()->getSchemaBuilder()->getColumns($model->getTable()) as $column) {
            if (preg_match('/^((tiny|small|medium|big)?int(eger)?[248]?|decimal|numeric|float[48]?|double( precision)?|real)$/i', $column['type_name'])) {
                $columns[] = $column['name'];
            }
        }
        foreach ($rules as $column => $rule) {
            foreach (is_array($rule) ? $rule : [$rule] as $one) {
                if ((is_string($one) || $one instanceof Stringable) && preg_match('/(^|\|)(numeric|integer|decimal)(:|\||$)/', (string) $one)) {
                    $columns[] = $column;
                }
            }
        }

        return array_values(array_unique($columns));
    }

    /** "1,500" where a number belongs can only be 1500. What is not that clear stays as it is, for the rules to refuse. */
    private function cleanNumbers(array $values, array $numbers, bool $strict, int $number): array
    {
        foreach ($numbers as $column) {
            if (is_string($values[$column] ?? null) && ! is_numeric($values[$column]) && trim($values[$column]) !== '') {
                if ($strict) {
                    $why = '"'.Str::limit($values[$column], 50).'" is not a plain number.';

                    throw new RowFailed($number, $why, null, [['column' => $column, 'value' => $values[$column], 'problem' => $why]]);
                }
                $values[$column] = Number::clean($values[$column]) ?? $values[$column];
            }
        }

        return $values;
    }

    private function validate(array $values, array $rules, int $number): void
    {
        try {
            if ($rules !== []) {
                Validator::make($values, $rules)->validate();
            }
        } catch (Throwable $e) {
            throw $this->rowFailed($number, $e);
        }
    }

    private function rowFailed(int $number, Throwable $e): RowFailed
    {
        $problems = [];
        foreach ($e instanceof ValidationException ? $e->errors() : [] as $column => $messages) {
            foreach ($messages as $problem) {
                $problems[] = ['column' => $column, 'value' => Arr::get($e->validator->getData(), $column), 'problem' => $problem];
            }
        }

        return new RowFailed($number, Reason::of($e), $e, $problems);
    }

    /** The rows and the place reached are saved together or not at all. */
    private function saveBlock(SheetImport $import, array $block, int $sheet, int $last, int $read): void
    {
        $upload = $import->upload;

        $saved = $upload->getConnection()->transaction(function () use ($import, $upload, $block, $sheet, $last, $read) {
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

            return $saved;
        });

        $upload->refresh();
        Tell::event(new BlockSaved($upload, $read, $saved['added'], $saved['repeated']));
    }

    /** @return array{array<int, string>, array<int, int>} column => heading, and the columns that repeat a heading => the first with it */
    private function headings(SheetImport $import, array $cells): array
    {
        $this->checkFormulas($cells, $import->headingRow());

        $found = array_filter(array_map(fn (mixed $value) => Str::slug((string) $value, '_'), $cells), fn (string $heading) => $heading !== '');
        $allowed = $import->allowsRepeatedHeadings();
        $headings = $repeats = [];

        foreach ($found as $column => $heading) {
            // two columns under one heading: price, price_2. When that is not allowed, the second is empty and must not
            // take the name of a column that is called "Price 2"
            for ($name = $heading, $n = 2; in_array($name, $headings, true) || (! $allowed && $name !== $heading && in_array($name, $found, true)); $n++) {
                $name = $heading.'_'.$n;
            }
            $headings[$column] = $name;

            if (! $allowed && ($first = array_search($heading, $found, true)) !== $column) {
                $repeats[$column] = $first;
            }
        }

        return [$headings, $repeats];
    }

    /** A value the import would never be given, such as an amount, must not be lost without a word. */
    private function checkCells(SheetImport $import, array $cells, array $headings, array $titles, int $number): void
    {
        $ignored = $import->ignoresColumnsWithoutHeading();
        $this->checkFormulas($ignored ? array_intersect_key($cells, $headings) : $cells, $number);

        foreach ($ignored ? [] : array_diff_key($cells, $headings) as $column => $value) {
            if ($this->blank([$value])) {
                continue;
            }

            $title = $titles[$column] ?? null;

            $why = 'Column '.Column::letters($column).' holds a value but '.($this->blank([$title])
                ? 'has no heading.'
                : 'its heading "'.Str::limit((string) $title, 50).'" cannot be used. Give it a name in plain letters or numbers.');

            throw new RowFailed($number, $why, null, [['column' => Column::letters($column), 'value' => $value, 'problem' => $why]]);
        }
    }

    private function checkFormulas(array $cells, int $number): void
    {
        $problems = [];
        foreach (array_keys($cells, MissingResult::Formula, true) as $column) {
            $problems[] = ['column' => Column::letters($column), 'value' => null, 'problem' => 'Cell '.Column::letters($column).$number
                .' holds a formula without a saved result. Open the file in Excel, save it and send it again.'];
        }

        if ($problems !== []) {
            throw new RowFailed($number, $problems[0]['problem'], null, $problems);
        }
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

        if (! $upload->fileExists()) {
            throw new SheetloadException('The uploaded file is no longer there.');
        }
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
        Tell::event(new FileFailed($upload));
        Tell::safely(fn () => $import?->failed());
    }

    /** Something wrong in the file is for the person who sent it; anything else belongs in the log. */
    private function isAboutTheFile(Throwable $e): bool
    {
        if (Reason::database($e)) {
            return false;
        }
        $cause = $e instanceof RowFailed ? $e->getPrevious() ?? $e : $e;

        return $cause instanceof SheetloadException || $cause instanceof ValidationException;
    }
}
