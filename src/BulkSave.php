<?php

namespace Tekkenking\Sheetload;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/** Saves a block with a few large statements instead of one or more for each row, and never the same record twice. */
class BulkSave
{
    /** Values in one statement: SQLite allows 32,766 and MySQL 65,535. */
    private const VALUES = 30000;

    private Model $model;

    public function __construct(private readonly SheetImport $import)
    {
        $this->model = new ($import->model());
    }

    /**
     * Databases only refuse a repeated record when a unique index says so. Without one, MySQL would add duplicates
     * without a word, so the file is not started.
     */
    public function checkTable(): void
    {
        $unique = $this->import->uniqueBy();
        if ($unique === []) {
            return;
        }

        sort($unique);
        foreach ($this->model->getConnection()->getSchemaBuilder()->getIndexes($this->model->getTable()) as $index) {
            $columns = $index['columns'];
            sort($columns);
            if ($index['unique'] && $columns === $unique) {
                return;
            }
        }

        throw new SheetloadException('The table "'.$this->model->getTable().'" needs a unique index on ('.implode(', ', $this->import->uniqueBy())
            .') before '.$this->import::class.' can be loaded without duplicates.');
    }

    /**
     * @param  non-empty-array<int, array<string, mixed>>  $rows
     * @return array{added: int, repeated: int}
     */
    public function save(array $rows): array
    {
        $unique = $this->import->uniqueBy();
        $update = $this->import->onDuplicate() === OnDuplicate::Update;
        $records = [];

        $time = $this->model->freshTimestampString();
        $now = $this->model->usesTimestamps()
            ? array_fill_keys(array_filter([$this->model->getCreatedAtColumn(), $this->model->getUpdatedAtColumn()]), $time)
            : [];

        foreach ($rows as $number => $values) {
            $record = $this->record($values, $now);

            if ($unique === []) {
                $records[] = $record;

                continue;
            }

            $key = $this->key($record, $unique, $number);
            if ($update || ! isset($records[$key])) {      // within the block: the last one wins on update, else the first
                $records[$key] = $record;
            }
        }

        $there = $unique === [] ? 0 : $this->alreadyThere($records, $unique);

        // one statement needs the same columns in every record
        foreach ($this->alike($records) as $group) {
            foreach (array_chunk($group, max(1, intdiv(self::VALUES, max(1, count($group[0]))))) as $chunk) {
                $unique === []
                    ? $this->model->newQuery()->toBase()->insert($chunk)
                    : $this->model->newQuery()->toBase()->upsert($chunk, $unique, $this->written(array_keys($chunk[0]), $unique, $update));
            }
        }

        return ['added' => count($records) - $there, 'repeated' => count($rows) - count($records) + $there];
    }

    /** The values as the model would store them: casts, mutators, generated ids, and timestamps unless the row has its own. */
    private function record(array $values, array $now): array
    {
        $model = (clone $this->model)->forceFill($values);

        if ($model->usesUniqueIds()) {
            $model->setUniqueIds();
        }

        return $model->getAttributes() + $now;
    }

    /** What the model keeps of the values, without what it adds itself. @return array<string, mixed> */
    public function stored(array $values): array
    {
        return (clone $this->model)->forceFill($values)->getAttributes();
    }

    public function expression(Expression $expression): float|int|string
    {
        return $expression->getValue($this->model->getConnection()->getQueryGrammar());
    }

    /** Which record the row is about, as save() will ask. */
    public function checkKey(array $values, int $number): string
    {
        try {
            return $this->key($this->record($values, []), $this->import->uniqueBy(), $number);
        } catch (RowFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RowFailed($number, Reason::of($e), $e);
        }
    }

    private function key(array $record, array $unique, int $number): string
    {
        $key = [];
        foreach ($unique as $column) {
            // a unique index lets any number of empty values in
            $key[] = isset($record[$column]) ? (string) $record[$column] : throw new RowFailed($number, '"'.$column.'" is empty, and it is what tells one record from another.');
        }

        return json_encode($key, JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function alreadyThere(array $records, array $unique): int
    {
        $count = 0;

        foreach (array_chunk($records, max(1, intdiv(self::VALUES, count($unique)))) as $chunk) {
            $query = $this->model->newQuery()->toBase();

            if (count($unique) === 1) {
                $query->whereIn($unique[0], array_column($chunk, $unique[0]));
            } else {
                $query->where(function ($any) use ($chunk, $unique) {
                    foreach ($chunk as $record) {
                        $any->orWhere(function ($all) use ($record, $unique) {
                            foreach ($unique as $column) {
                                $all->where($column, $record[$column]);
                            }
                        });
                    }
                });
            }

            $count += $query->count();
        }

        return $count;
    }

    /** What an existing record gets: the sheet's values, or its own key again, which changes nothing. */
    private function written(array $columns, array $unique, bool $update): array
    {
        $keep = [...$unique, $this->model->getKeyName(), $this->model->getCreatedAtColumn()];
        $changed = $update ? array_values(array_diff($columns, $keep)) : [];

        if ($changed !== []) {
            return $changed;
        }

        $connection = $this->model->getConnection();

        return [$unique[0] => $connection->raw($connection->getQueryGrammar()->wrap($this->model->getTable().'.'.$unique[0]))];
    }

    /** @return list<list<array<string, mixed>>> */
    private function alike(array $records): array
    {
        $groups = [];
        foreach ($records as $record) {
            ksort($record);
            $groups[implode('|', array_keys($record))][] = $record;
        }

        return array_values($groups);
    }
}
