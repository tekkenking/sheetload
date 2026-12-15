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
    public static bool $ignores = false;
    /** @var list<string> what was asked for in map(), rules() and save(), and the sheet it was asked on */
    public static array $seen = [];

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

    public function ignoresColumnsWithoutHeading(): bool
    {
        return self::$ignores;
    }

    public function save(array $rows): array
    {
        self::$seen[] = 'save '.$this->sheetName.' '.implode(',', array_keys($rows));

        return parent::save($rows);
    }

    public function failed(): void
    {
        self::$seen[] = 'failed '.$this->sheetName;
    }

    public function rules(): array
    {
        self::$seen[] = 'rules '.$this->sheetName;

        return ['name' => 'required'];
    }

    public function map(array $row): ?array
    {
        self::$seen[] = 'map '.$this->sheetName.' '.$row['customer_code'];
        if (self::$onRow) {
            (self::$onRow)($row);
        }

        return $row['customer_code'] === 'TOTAL' ? null : [
            'code' => $row['customer_code'], 'name' => $row['name'], 'balance' => $row['balance'],
            'joined' => ExcelDate::parse($row['joined'], 'd/m/Y'),
        ];
    }
}
