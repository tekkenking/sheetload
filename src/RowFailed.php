<?php

namespace Tekkenking\Sheetload;

use Throwable;

/** A row the file cannot go past, or one that is set aside when the import allows it. */
class RowFailed extends SheetloadException
{
    /** @var non-empty-list<array{column: string, value: mixed, problem: string}> everything wrong with the row */
    public readonly array $problems;

    /** @param  list<array{column: string, value: mixed, problem: string}>  $problems  when more is known than why */
    public function __construct(public readonly int $row, string $why, ?Throwable $previous = null, array $problems = [])
    {
        $this->problems = $problems ?: [['column' => '', 'value' => null, 'problem' => $why]];

        parent::__construct($why, 0, $previous);
    }
}
