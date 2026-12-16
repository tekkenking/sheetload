<?php

namespace Tekkenking\Sheetload\Tests;

/** A cell of a test workbook, written as given after its address. */
class Formula
{
    public function __construct(public readonly string $xml)
    {
    }
}
