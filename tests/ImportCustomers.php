<?php

namespace Tekkenking\Sheetload\Tests;

use Tekkenking\Sheetload\ExcelDate;
use Tekkenking\Sheetload\OnBadRow;
use Tekkenking\Sheetload\OnDuplicate;
use Tekkenking\Sheetload\SheetImport;

class ImportCustomers extends SheetImport
{
    public static OnDuplicate $duplicate = OnDuplicate::Skip;
    public static array $unique = ['code'];
    /** @var callable|null */
    public static $onRow = null;
    public static bool $ignores = false;
    public static OnBadRow $onBad = OnBadRow::Stop;
    public static ?float $limit = null;
    public static array $required = [];
    public static bool $repeatedHeadings = false;
    public static bool $conflicts = false;
    public static bool $strict = false;
    public static array $rules = ['name' => 'required'];
    /** @var callable|null */
    public static $check = null;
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

    public function onBadRow(): OnBadRow
    {
        return self::$onBad;
    }

    public function badRowLimit(): ?float
    {
        return self::$limit;
    }

    public function requiredHeadings(): array
    {
        return self::$required;
    }

    public function allowsRepeatedHeadings(): bool
    {
        return self::$repeatedHeadings;
    }

    public function strictNumbers(): bool
    {
        return self::$strict;
    }

    public function refusesConflictingRows(): bool
    {
        return self::$conflicts;
    }

    public function checkRows(array $rows): array
    {
        return self::$check ? (self::$check)($rows) : [];
    }

    public function ignoresColumnsWithoutHeading(): bool
    {
        return self::$ignores;
    }

    public function failed(): void
    {
        self::$seen[] = 'failed '.$this->sheetName;
    }

    public function rules(): array
    {
        self::$seen[] = 'rules '.$this->sheetName;

        return self::$rules;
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
