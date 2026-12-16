<?php

namespace Tekkenking\Sheetload\Tests;

use Tekkenking\Sheetload\ExcelDate;

class ImportOfExport extends ImportCustomers
{
    public function map(array $row): ?array
    {
        return ['code' => $row['customer_code'], 'name' => $row['name'], 'balance' => $row['balance'], 'joined' => ExcelDate::parse($row['joined'], 'Y-m-d')];
    }
}
