<?php

namespace Tekkenking\Sheetload;

use Illuminate\Database\Connection;

/**
 * One run at a time. The lock belongs to the database connection, or to an open file on other databases, so it goes
 * when the process does: a crash leaves nothing to clear by hand.
 */
class OneRun
{
    /** @var resource|null */
    private $file = null;

    /** @param  string  $work  different work has a lock of its own */
    public function __construct(private readonly Connection $connection, private readonly string $work = '')
    {
    }

    /** Runs the work, or returns false when another run is at it. */
    public function attempt(callable $work): bool
    {
        if (! $this->take()) {
            return false;
        }

        try {
            $work();
        } finally {
            $this->release();
        }

        return true;
    }

    private function take(): bool
    {
        $held = match ($this->connection->getDriverName()) {
            'mysql', 'mariadb' => $this->ask('select get_lock(?, 0) as held', $this->name()),
            'pgsql' => $this->ask('select pg_try_advisory_lock(?) as held', crc32($this->name())),
            default => ($this->file = fopen(storage_path('framework/'.$this->name()), 'c')) && flock($this->file, LOCK_EX | LOCK_NB),
        };

        return (bool) (is_numeric($held) ? (int) $held : $held);
    }

    private function release(): void
    {
        match ($this->connection->getDriverName()) {
            'mysql', 'mariadb' => $this->ask('select release_lock(?) as held', $this->name()),
            'pgsql' => $this->ask('select pg_advisory_unlock(?) as held', crc32($this->name())),
            default => fclose($this->file),
        };
    }

    /** On the writing connection: a replica knows nothing of the lock. */
    private function ask(string $sql, string|int $name): mixed
    {
        return $this->connection->selectOne($sql, [$name], false)->held;
    }

    private function name(): string
    {
        return 'sheetload-'.($this->work === '' ? '' : $this->work.'-').md5($this->connection->getDatabaseName().'|'.$this->connection->getTablePrefix());
    }
}
