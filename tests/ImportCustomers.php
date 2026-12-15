<?php

namespace Tekkenking\Sheetload\Tests;

use Tekkenking\Sheetload\ExcelDate;
use Tekkenking\Sheetload\OnDuplicate;
use Tekkenking\Sheetload\SheetImport;

class ImportCustomers extends SheetImport
{
    public static OnDuplicate $duplicate = OnDuplicate::Skip;
    public static array $unique = ['code'];
    /** @var callable|null */
    public static $onRow = null;

    public function model(): string
    {
        return Customer::class;
    }

    public function uniqueBy(): array
    {
        return self::$unique;
    }

    public function onDuplicate(): OnDuplicate
    {
        return self::$duplicate;
    }

    public function rules(): array
    {
        return ['name' => 'required'];
    }

    public function map(array $row): ?array
    {
        if (self::$onRow) {
            (self::$onRow)($row);
        }

        return $row['customer_code'] === 'TOTAL' ? null : [
            'code' => $row['customer_code'], 'name' => $row['name'], 'balance' => $row['balance'],
            'joined' => ExcelDate::parse($row['joined'], 'd/m/Y'),
        ];
    }
}
