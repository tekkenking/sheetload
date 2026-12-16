<?php

namespace Tekkenking\Sheetload\Tests;

/** An amount as applications keep it: nothing of it can be seen from outside. */
class Money
{
    public function __construct(private readonly int $kobo)
    {
    }

    public function kobo(): int
    {
        return $this->kobo;
    }
}
