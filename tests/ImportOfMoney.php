<?php

namespace Tekkenking\Sheetload\Tests;

class ImportOfMoney extends ImportCustomers
{
    /** @var callable */
    public static $values;

    public function model(): string
    {
        return CustomerWithMoney::class;
    }

    public function map(array $row): ?array
    {
        return (self::$values)($row);
    }
}
