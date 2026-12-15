<?php

namespace Tekkenking\Sheetload\Tests;

class ImportThatRemembers extends ImportCustomers
{
    private array $codes = [];

    public function checkRows(array $rows): array
    {
        $bad = [];
        foreach ($rows as $number => $row) {
            if (isset($this->codes[$row['code']])) {
                $bad[$number] = 'Twice in this file.';
            }
            $this->codes[$row['code']] = true;
        }

        return $bad;
    }
}
