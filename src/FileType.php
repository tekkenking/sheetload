<?php

namespace Tekkenking\Sheetload;

use PhpOffice\PhpSpreadsheet\Reader\Xls as XlsLibrary;

/** The kinds of file that can be loaded, told apart by what is in the file: names are often wrong. */
enum FileType: string
{
    case Xlsx = 'xlsx';
    case Xls = 'xls';
    case Csv = 'csv';

    public static function of(string $path, string $name): self
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $start = (string) @file_get_contents($path, length: 8192);

        if ($start === '') {
            throw new SheetloadException('The file is empty.');
        }
        if (! in_array($extension, ['xlsx', 'xls', 'csv'], true)) {
            throw new SheetloadException('Only Excel files (.xlsx, .xls) and .csv files can be loaded.');
        }

        if (str_starts_with($start, "PK\x03\x04")) {
            return self::Xlsx;
        }
        if (str_starts_with($start, "\xD0\xCF\x11\xE0")) {
            if ($extension === 'xlsx') {      // Excel puts a protected .xlsx in the old container
                throw new SheetloadException('The workbook is protected by a password. Remove the password and send it again.');
            }
            if (! class_exists(XlsLibrary::class)) {
                throw new SheetloadException('Old Excel files (.xls) cannot be loaded here. Save the file as .xlsx and send it again.');
            }

            return self::Xls;
        }
        $utf16 = str_starts_with($start, "\xFF\xFE") || str_starts_with($start, "\xFE\xFF");
        if ($extension === 'csv' && ($utf16 || ! str_contains($start, "\0"))) {
            return self::Csv;
        }

        throw new SheetloadException($extension === 'csv'
            ? 'The file is not a .csv file.'
            : 'The file is not an Excel workbook, whatever its name says. Open it in Excel, save it as .xlsx and send it again.');
    }

    public function reader(string $path, SheetImport $import): Reader
    {
        return match ($this) {
            self::Xlsx => new XlsxReader($path),
            self::Xls => new XlsReader($path),
            self::Csv => new CsvReader($path, $import->csvSeparator(), $import->csvEncoding()),
        };
    }
}
