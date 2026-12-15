<?php

namespace Tekkenking\Sheetload;

use Throwable;

/** A row the file cannot go past. */
class RowFailed extends SheetloadException
{
    public function __construct(public readonly int $row, string $why, ?Throwable $previous = null)
    {
        parent::__construct($why, 0, $previous);
    }
}
