<?php

namespace Tekkenking\Sheetload;

use BackedEnum;
use DateTimeInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Stringable;
use Tekkenking\Sheetload\Events\ExportFailed;
use Tekkenking\Sheetload\Events\ExportReady;
use Throwable;
use UnitEnum;

/** Writes one export, block by block. */
class Exporter
{
    /** The key of each record once more, under a name no other column takes: a join can put another "id" in its place. */
    private const KEY = 'sheetload_own_key';

    public function export(SheetDownload $download): void
    {
        $folder = $this->folder($download);
        (new Filesystem())->deleteDirectory($folder);      // what a run that was cut short left behind

        if ($download->attempts >= (int) config('sheetload.attempts')) {
            $this->fail($download, null, 'Writing was cut short '.$download->attempts.' times. The server may have run out of memory or been restarted.');

            return;
        }

        $download->fill(['status' => SheetDownload::WRITING, 'attempts' => $download->attempts + 1, 'rows_total' => null, 'rows_read' => 0, 'rows_written' => 0])->save();
        $export = null;

        try {
            $export = $this->make($download);
            if (! mkdir($folder, 0700, true)) {
                throw new SheetloadException('No temporary folder can be made.');
            }

            $file = $this->write($export, $folder);
            $path = trim(config('sheetload.folder'), '/').'/exports/'.Str::uuid().'.'.$this->type($download);
            $stream = fopen($file, 'r');
            $kept = Storage::disk($download->disk)->put($path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (! $kept) {
                throw new SheetloadException('The file could not be kept on the server.');
            }

            try {
                $this->update($download, ['status' => SheetDownload::DONE, 'path' => $path, 'finished_at' => now()]);
            } catch (Throwable $e) {
                Storage::disk($download->disk)->delete($path);

                throw $e;
            }
        } catch (Superseded) {
            return;      // another run has started on it: it is that run's to finish
        } catch (Throwable $e) {
            if (! $e instanceof SheetloadException || Reason::database($e)) {
                report($e);
            }
            $this->fail($download, $export, Reason::of($e));

            return;
        } finally {
            (new Filesystem())->deleteDirectory($folder);
        }

        Tell::event(new ExportReady($download));
        Tell::safely(fn () => $export->done());
    }

    private function write(SheetExport $export, string $folder): string
    {
        $download = $export->download;
        $headings = array_map(strval(...), array_values($export->headings()));
        $numbers = array_intersect($headings, $export->numbers());
        if ($unknown = array_diff($export->numbers(), $headings)) {
            throw new LogicException($export::class.'::numbers() names "'.implode('", "', $unknown).'", which is not in headings().');
        }
        $excel = $this->type($download) === 'xlsx';
        $query = $this->query($export);

        // what is added from now on is left out, so that the end is in sight
        $last = $this->fetch((clone $query)->orderByDesc($this->key($query))->limit(1))->first();
        $this->update($download, ['rows_total' => $query->toBase()->getCountForPagination()]);

        $writer = $excel
            ? new XlsxWriter($folder, $headings, $export->sheetName(), $export->dateFormat())
            : new CsvWriter($folder.'/export.csv', $headings, $export->csvSeparator(), $export->csvForExcel());

        foreach ($last ? $this->blocks($query->where($this->key($query), '<=', $this->takeKey($last))) : [] as $records) {
            $written = 0;
            foreach ($records as $record) {
                $cells = $export->map($record);
                if ($cells === null) {
                    continue;
                }
                if (count($cells) !== count($headings)) {
                    throw new LogicException($export::class.'::map() gives '.count($cells).' cells, and there are '.count($headings).' headings.');
                }
                $cells = array_map($this->cell(...), array_values($cells));
                foreach ($numbers as $column => $heading) {
                    $number = $this->number($cells[$column], $heading, $export->strictNumbers());
                    $cells[$column] = $excel && is_string($number) && is_numeric($number) ? Number::small($number) : $number;      // a .csv has no types
                }
                $writer->row($cells);
                $written++;
            }
            $this->update($download, ['rows_read' => $download->rows_read + count($records), 'rows_written' => $download->rows_written + $written]);
        }

        return $writer->finish();
    }

    /** The query of the export, made safe to read a block at a time. */
    private function query(SheetExport $export): Builder
    {
        $query = $export->query();
        $base = $query->getQuery();

        if ($query->getModel()->getKeyName() === null || is_array($query->getModel()->getKeyName())) {
            throw new LogicException($export::class.'::query() needs a model with a key of one column.');
        }
        if ($base->orders || $base->limit !== null || $base->offset || $base->unions) {
            throw new LogicException($export::class.'::query() must have no order, limit, offset or union: records are read a block at a time in the order of their key.');
        }

        // "a or b" and then "after the last one read" must not become "a, or b after the last one read"
        if ($base->wheres) {
            [$wheres, $bindings] = [$base->wheres, $base->getRawBindings()['where']];
            $base->wheres = [];
            $base->setBindings([], 'where');
            $base->where(fn ($group) => $group->mergeWheres($wheres, $bindings));
        }

        return $query;
    }

    /**
     * Every block starts after the last key of the one before. Counting pages instead would repeat or pass over a
     * record whenever one was added or deleted meanwhile, and get slower with every page.
     *
     * @return Generator<int, \Illuminate\Database\Eloquent\Collection<int, Model>>
     */
    private function blocks(Builder $query): Generator
    {
        $size = max(1, (int) config('sheetload.block'));
        $key = $this->key($query);
        $after = null;

        do {
            $records = $this->fetch((clone $query)->when($after !== null, fn ($query) => $query->where($key, '>', $after))->orderBy($key)->limit($size + 1));
            $more = $records->count() > $size;
            $keys = [];

            foreach ($records as $record) {
                $keys[] = $own = $this->takeKey($record);
                if ($own === $after) {
                    throw new LogicException('The query gives '.$record::class.' '.$after.' more than once, so some would be lost between two blocks. Use with() or whereHas() instead of a join.');
                }
                $after = $own;
            }
            if ($more) {
                $records->pop();
                $after = $keys[$size - 1];
            }
            if ($records->isNotEmpty()) {
                yield $records;
            }
        } while ($more);
    }

    private function key(Builder $query): string
    {
        return $query->getModel()->getQualifiedKeyName();
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, Model> each with its own key beside what the query selects */
    private function fetch(Builder $query): \Illuminate\Database\Eloquent\Collection
    {
        $query = $query->applyScopes()->withoutGlobalScopes();      // now, as a scope can select columns too: the key comes last

        if ($query->getQuery()->columns === null) {
            $query->select('*');
        }

        return $query->addSelect($this->key($query).' as '.self::KEY)->get();
    }

    /** The record's own key. map() is to find it under its usual name, and nothing of what was added here. */
    private function takeKey(Model $record): mixed
    {
        $row = $record->getRawOriginal();
        $name = $record->getKeyName();

        if (! array_key_exists($name, $row)) {
            throw new LogicException('The query does not select the key of '.$record::class.', by which the records are read.');
        }
        if ((string) $row[$name] !== (string) $row[self::KEY]) {
            throw new LogicException('The query gives '.$record::class.' an "'.$name.'" that is not its own, so another column has taken its place. Select the columns by name, and the other under a name of its own: '
                .'->select(\''.$record->getTable().'.*\', \'other.'.$name.' as other_'.$name.'\').');
        }
        unset($record[self::KEY]);

        return $row[self::KEY];
    }

    private function cell(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_scalar($value), $value instanceof DateTimeInterface => $value,
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof Stringable => (string) $value,
            default => throw new LogicException('map() gives a cell that is '.get_debug_type($value).'. A cell takes a number, a text, true or false, a date or null.'),
        };
    }

    /** A text such as "₦1,500.00" as a plain "1500.00". */
    private function number(mixed $value, string $heading, bool $strict): mixed
    {
        if (! is_string($value) || trim($value) === '' || is_numeric($value)) {
            return $value;
        }
        if ($strict) {
            throw new SheetloadException('"'.Str::limit($value, 50).'" under "'.$heading.'" is not a plain number.');
        }

        return Number::clean($value) ?? throw new SheetloadException('"'.Str::limit($value, 50).'" under "'.$heading.'" is not clearly a number.');
    }

    /** Should another run have started on it, the export is that run's. */
    private function update(SheetDownload $download, array $values): void
    {
        $mine = $download->newQuery()->whereKey($download->getKey())->where(['status' => SheetDownload::WRITING, 'attempts' => $download->attempts]);

        if ((clone $mine)->update($values) === 0 && ! $mine->exists()) {      // MySQL says 0 when nothing had to change
            throw new Superseded();
        }
        $download->refresh();
    }

    private function make(SheetDownload $download): SheetExport
    {
        if (! is_subclass_of($download->export, SheetExport::class)) {
            throw new SheetloadException('"'.$download->export.'" is not an export of this application.');
        }

        $export = app($download->export);
        $export->download = $download;

        return $export;
    }

    private function type(SheetDownload $download): string
    {
        return strtolower(pathinfo($download->name, PATHINFO_EXTENSION));
    }

    /** The same for every run of an export, so that the next one finds what a crash left. */
    private function folder(SheetDownload $download): string
    {
        return sys_get_temp_dir().'/sheetload-export-'.md5(base_path().'|'.$download->getConnection()->getDatabaseName()).'-'.$download->getKey();
    }

    private function fail(SheetDownload $download, ?SheetExport $export, string $why): void
    {
        $download->refresh()->fill(['status' => SheetDownload::FAILED, 'failure' => Str::limit($why, 1000)])->save();
        Tell::event(new ExportFailed($download));
        Tell::safely(fn () => $export?->failed());
    }
}
