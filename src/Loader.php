<?php

namespace Tekkenking\Sheetload;

use Generator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
            $this->read($import, FileType::from(pathinfo($upload->path, PATHINFO_EXTENSION))->reader($path, $import));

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

    private function read(SheetImport $import, Reader $reader): void
    {
        $upload = $import->upload;
        [$sheetReached, $rowReached] = [(int) $upload->sheet, (int) $upload->row];
        $index = 0;

        foreach ($reader->sheets() as $name => $rows) {
            if ($index >= $sheetReached && ($name === '' || $import->wantsSheet($name))) {
                $import->sheetName = $name;
                $this->readSheet($import, $rows, $index, $index === $sheetReached ? $rowReached : 0);
                $import->sheetName = '';      // what goes wrong between two sheets is on neither
            }
            $index++;
        }
    }

    /** @param  Generator<int, array<int, mixed>>  $rows */
    private function readSheet(SheetImport $import, Generator $rows, int $sheet, int $reached): void
    {
        $headings = $titles = [];
        $block = [];
        $read = 0;
        $last = 0;

        foreach ($rows as $number => $cells) {
            if ($number === $import->headingRow()) {
                $headings = $this->headings($titles = $cells);
            }
            if ($number <= max($reached, $import->headingRow()) || $this->blank($cells)) {
                continue;
            }
            if ($headings === []) {
                throw new SheetloadException('Row '.$import->headingRow().' of the sheet holds no headings.');
            }

            if (! $import->ignoresColumnsWithoutHeading()) {
                $this->checkColumns(array_diff_key($cells, $headings), $titles, $number);
            }

            $row = [];
            foreach ($headings as $column => $heading) {
                $row[$heading] = $cells[$column] ?? null;
            }

            $values = $this->map($import, $row, $number);
            if ($values !== null) {
                $block[$number] = $values;
            }
            $last = $number;

            if (++$read >= (int) config('sheetload.block')) {
                $this->saveBlock($import, $block, $sheet, $last, $read);
                $block = [];
                $read = 0;
            }
        }

        if ($read > 0) {
            $this->saveBlock($import, $block, $sheet, $last, $read);
        }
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
            throw new RowFailed($number, $e->getMessage(), $e);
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

            throw new RowFailed($number, 'Column '.$this->letters($column).' holds a value but '.($this->blank([$title])
                ? 'has no heading.'
                : 'its heading "'.Str::limit((string) $title, 50).'" cannot be used. Give it a name in plain letters or numbers.'));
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
