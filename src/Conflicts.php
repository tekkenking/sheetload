<?php

namespace Tekkenking\Sheetload;

use DateTimeInterface;
use Generator;
use Illuminate\Contracts\Database\Query\Expression;
use LogicException;
use Stringable;
use UnitEnum;

/**
 * Finds the rows of a file that speak of the same record with different values.
 *
 * Rows far apart can only be compared when all of them are remembered, and a large file has too many for the memory.
 * So a short note of each row (a fingerprint of its key, one of its values, and its place) goes to one of 64 temporary
 * files, chosen by the key: rows with the same key meet in the same file, and the files are gone through one by one.
 */
class Conflicts
{
    private const FILES = 64;

    /** Key 16 bytes, values 8, place 8 (sheet and row), and whether the row is saved already. */
    private const NOTE = 33;

    /** @var array<int, resource> */
    private array $files = [];

    /** @var array<int, string> written together, as one note at a time would be slow */
    private array $waiting = [];

    private BulkSave $keys;

    public function __construct(private readonly SheetImport $import)
    {
        $this->keys = new BulkSave($import);
    }

    /** @param  bool  $saved  it is in the table: others can be wrong about it, but it is not bad itself */
    public function add(array $values, int $sheet, int $row, bool $saved = false): void
    {
        foreach ($this->import->uniqueBy() as $column) {
            if (! array_key_exists($column, $values)) {
                throw new LogicException('refusesConflictingRows() needs "'.$column.'" of uniqueBy() in what '.$this->import::class.'::map() returns.');
            }
            if ($values[$column] === null) {
                return;      // filled in by the import's own save(): nothing to compare yet
            }
        }

        $key = hash('xxh128', $this->keys->checkKey($values, $row), true);
        $file = ord($key[0]) % self::FILES;
        $this->waiting[$file] = ($this->waiting[$file] ?? '').$key.hash('xxh3', $this->text($values), true).pack('PC', $sheet << 32 | $row, (int) $saved);

        if (strlen($this->waiting[$file]) >= 8192) {
            $this->write($file);
        }
    }

    /**
     * @param  int  $most  how many rows to give; the count goes on
     * @return array{list<array{int, int, int, int}>, int} the first ones in the order of the file (sheet, row, and sheet and row of the other one), and how many there are
     */
    public function find(int $most): array
    {
        $found = [];
        $count = 0;

        foreach (array_keys($this->waiting) as $file) {
            $this->write($file);
            $first = $second = [];      // for each key its first row, and the first that does not agree with it

            foreach ($this->notes($file) as [$key, $values, $place]) {
                if (! isset($first[$key])) {
                    $first[$key] = [$values, $place];
                } elseif (! isset($second[$key]) && $first[$key][0] !== $values) {
                    $second[$key] = $place;
                }
            }

            foreach ($second === [] ? [] : $this->notes($file) as [$key, $values, $place, $saved]) {
                if (! isset($second[$key]) || $saved) {
                    continue;
                }
                $found[$place] = $first[$key][0] === $values ? $second[$key] : $first[$key][1];
                $count++;

                if (count($found) > 2 * $most) {
                    ksort($found);
                    $found = array_slice($found, 0, $most, true);
                }
            }
            fclose($this->files[$file]);
            unset($this->files[$file]);
        }

        ksort($found);
        $rows = [];
        foreach (array_slice($found, 0, $most, true) as $place => $other) {
            $rows[] = [$place >> 32, $place & 0xFFFFFFFF, $other >> 32, $other & 0xFFFFFFFF];
        }

        return [$rows, $count];
    }

    /** @return Generator<int, array{string, string, int, int}> */
    private function notes(int $file): Generator
    {
        rewind($this->files[$file]);

        while (($notes = (string) fread($this->files[$file], self::NOTE * 248)) !== '') {
            foreach (str_split($notes, self::NOTE) as $note) {
                ['place' => $place, 'saved' => $saved] = unpack('Pplace/Csaved', $note, 24);
                yield [substr($note, 0, 16), substr($note, 16, 8), $place, $saved];
            }
        }
    }

    private function write(int $file): void
    {
        $this->files[$file] ??= tmpfile() ?: throw new SheetloadException('No temporary file can be made.');

        if (fwrite($this->files[$file], $this->waiting[$file]) !== strlen($this->waiting[$file])) {
            throw new SheetloadException('The disk is full: the rows of the file cannot be compared.');
        }
        $this->waiting[$file] = '';
    }

    /**
     * What map() gave, so that 5 and 5.0 are the same and so are two objects for one date. Of any other object, what the
     * model stores of it: an object does not show from outside what it holds.
     */
    private function text(array $values): string
    {
        $hidden = array_filter($values, $this->hides(...));
        $values = array_map($this->plain(...), array_diff_key($values, $hidden) + ($hidden === [] ? [] : $this->stored($values, $hidden)));
        ksort($values);

        return serialize($values);
    }

    private function hides(mixed $value): bool
    {
        return is_array($value) ? array_filter($value, $this->hides(...)) !== [] : is_object($value) && ! $value instanceof DateTimeInterface && ! $value instanceof UnitEnum;
    }

    private function plain(mixed $value): array|string|null
    {
        return match (true) {
            $value === null => null,
            is_array($value) => array_map($this->plain(...), $value),
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s.u'),
            $value instanceof UnitEnum => $value->name,
            default => (string) $value,
        };
    }

    /**
     * @param  array<string, mixed>  $hidden  the values that are objects, or hold some
     * @return array<string, mixed> the columns they are stored in
     */
    private function stored(array $values, array $hidden): array
    {
        $once = $this->keys->stored($values);
        $again = $this->keys->stored($values);
        $apart = array_diff_key($hidden, $once);      // a cast can store one object in columns of other names
        $columns = array_intersect_key($once, $hidden) + ($apart === [] ? [] : array_diff_key($once, $values));

        foreach ($columns as $column => $value) {
            if ($value instanceof Expression) {
                $columns[$column] = $again[$column] = (string) $this->keys->expression($value);
            } elseif ($value instanceof Stringable) {
                [$columns[$column], $again[$column]] = [(string) $value, (string) $again[$column]];
            }
            // encrypted, for one: other each time, though the value is the same
            if ($this->hides($columns[$column]) || $this->plain($columns[$column]) !== $this->plain($again[$column] ?? null)) {
                $names = isset($hidden[$column]) ? $column : implode('", "', array_keys($apart));

                throw new LogicException('refusesConflictingRows() cannot compare "'.$names.'": '.$this->import::class.'::map() gives an object ('.get_debug_type($hidden[$column] ?? reset($apart)).'), and what '
                    .$this->import->model().' stores of it is no plain value, or another each time. Give a text or a number instead.');
            }
        }

        return $columns;
    }
}
