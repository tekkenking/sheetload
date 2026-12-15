<?php

namespace Tekkenking\Sheetload\Tests;

class ImportOfMarch extends ImportCustomers
{
    public function wantsSheet(string $name): bool
    {
        return $name === 'March';
    }
}
