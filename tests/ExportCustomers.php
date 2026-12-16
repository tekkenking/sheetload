<?php

namespace Tekkenking\Sheetload\Tests;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tekkenking\Sheetload\SheetExport;

class ExportCustomers extends SheetExport
{
    public static array $headings;
    /** @var callable */
    public static $query;
    /** @var callable */
    public static $map;
    public static bool $forExcel;
    public static array $numbers;
    public static bool $strict;
    /** @var list<string> */
    public static array $told;

    public static function reset(): void
    {
        self::$headings = ['Code', 'Name', 'Balance', 'Joined'];
        self::$query = fn () => Customer::query();
        self::$map = fn (Model $customer) => [$customer->code, $customer->name, $customer->balance === null ? null : (float) $customer->balance, $customer->joined];
        self::$forExcel = true;
        self::$numbers = [];
        self::$strict = false;
        self::$told = [];
    }

    public function query(): Builder
    {
        return (self::$query)($this);
    }

    public function headings(): array
    {
        return self::$headings;
    }

    public function map(Model $record): ?array
    {
        return (self::$map)($record);
    }

    public function numbers(): array
    {
        return self::$numbers;
    }

    public function strictNumbers(): bool
    {
        return self::$strict;
    }

    public function sheetName(): string
    {
        return 'Customers: all [2026]';
    }

    public function csvForExcel(): bool
    {
        return self::$forExcel;
    }

    public function done(): void
    {
        self::$told[] = 'done '.$this->download->rows_written;
    }

    public function failed(): void
    {
        self::$told[] = 'failed '.$this->download->failure;
    }
}
