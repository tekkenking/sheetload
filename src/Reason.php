<?php

namespace Tekkenking\Sheetload;

use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/** What a person may be told about an error. The rest is for the log. */
class Reason
{
    /** A database error carries the whole statement, with up to a thousand rows of other people's data in it. */
    public static function of(Throwable $e): string
    {
        $database = self::database($e);
        if (! $database) {
            return $e->getMessage();
        }

        // words an import found for it itself are kept, unless they repeat the statement
        if (! $e instanceof PDOException && ! str_contains($e->getMessage(), $database->getMessage()) && ! str_contains($e->getMessage(), 'SQL: ')) {
            return $e->getMessage();
        }

        $said = $database instanceof QueryException ? (string) $database->getPrevious()?->getMessage() : $database->getMessage();

        // PostgreSQL goes on with the statement and the row on the next lines
        return 'The database gave an error: '.strtok($said, "\n");
    }

    /** The database error behind an exception, however often it was wrapped. */
    public static function database(Throwable $e): ?PDOException
    {
        for (; $e; $e = $e->getPrevious()) {
            if ($e instanceof PDOException) {
                return $e;
            }
        }

        return null;
    }
}
