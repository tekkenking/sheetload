<?php

namespace Tekkenking\Sheetload;

interface Writer
{
    /** @param  list<mixed>  $cells  numbers, texts, true or false, date objects or null */
    public function row(array $cells): void;

    /** Ends the file. @return string its path */
    public function finish(): string;
}
