<?php

namespace Tekkenking\Sheetload\Tests;

class ImportWithOwnSave extends ImportCustomers
{
    public function save(array $rows): array
    {
        self::$seen[] = 'save '.$this->sheetName.' '.implode(',', array_keys($rows));

        return parent::save(array_map(fn (array $row) => [...$row, 'code' => $row['code'] ?? 'made up'], $rows));
    }
}
