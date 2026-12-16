# Changelog

All notable changes to `tekkenking/sheetload` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.4.0] - 2026-12-16

Closes gaps found by an outside audit. **Files and exports that used to finish may now stop**, where their result was
wrong without a word. There is no new migration.

### Fixed

- An export lost rows and still ended as `done` when a join put another table's `id` in the place of the model's own.
  Such a query is now refused, with how to write it: `->select('payments.*', 'members.id as member_id')`. If you have
  exported a query with a join and without `select()`, export it again.
- A formula saved as `0` by a program that leaves the working out to Excel, as XlsxWriter does, was loaded as 0. It now
  makes its row bad, like any formula without a saved result. A 0 that Excel worked out is still a 0.
- A workbook that counts its dates from 1904 was loaded with every date 1,462 days early. It is now refused, `.xlsx` and
  `.xls`, with how to change it.
- `refusesConflictingRows()` took two objects for the same when their difference was in private properties, such as two
  money objects. They are compared by what the model's cast stores of them. Where that cannot be compared, the file stops.
- `JAN 2025` was cleaned to 2025, and `PEF 001` to 1: any three capital letters passed for a currency. Only real codes do.
- The minus sign U+2212, as in `−₦1,500.00`, is read as a minus. Such an amount was refused.

### Added

- The setting `currencies` and the list `Number::CURRENCIES`, to add codes or leave some out.

## [0.3.0] - 2026-12-16

Checks a file before it is loaded, writes exports, and closes ways in which a value could be lost or misread without a
word. **Files that used to load may now stop.** Run `php artisan migrate` after upgrading: `sheet_uploads` gets four
columns, and there is a new table, `sheet_downloads`.

### Added

- Exports: `Sheetload::export(ExportPayments::class, 'Payments.xlsx')` writes an `.xlsx` or `.csv` file of any size in the
  background. Extend `SheetExport` to say what it holds, and follow it and download it through `SheetDownload`.
  `numbers()` names the columns whose texts Excel must be able to add up, and cleans amounts such as `₦1,500.00`.
- The command `sheetload:export`, scheduled every minute. It does not wait for imports, nor they for it.
- The events `ExportQueued`, `ExportReady` and `ExportFailed`, and the setting `keep_exports` (7 days).
- `Number::parse()`, to compute in `map()` with amounts such as `1,500`.
- `strictNumbers()`, in imports and exports: refuse such amounts instead of cleaning them.
- `onBadRow()`: check the whole file before anything is saved, then load it only if every row is good (`OnBadRow::Refuse`),
  or leave out the bad rows (`OnBadRow::Skip`), up to `badRowLimit()` percent. The default, `OnBadRow::Stop`, stops at the
  first bad row as before.
- A list of the bad rows with sheet, row, column, value and problem: `$upload->downloadProblems()`. It is deleted after
  `keep_problems` days by the new daily command `sheetload:clean`.
- `checkRows()`: check a block of rows with one query instead of one for each row.
- `requiredHeadings()`: a sheet without one of these columns is refused by name.
- `refusesConflictingRows()`: rows with the same `uniqueBy()` columns but other values are bad, each with the row number
  of the other one.
- `allowsRepeatedHeadings()` and `ExcelDate::parseBetween()`, to allow what is now refused (see below).
- The setting `keep_failed`: days until the file of a failed upload is deleted. Off by default.
- Events: `FileQueued`, `FileChecked`, `BlockSaved`, `FileLoaded` and `FileFailed`, each with the upload. They can go to
  queued listeners.
- `rows_checked`, `rows_bad`, `problems` and `checked_at` on an upload, and the status `checking`.
- README: when to use Sheetload and when Laravel Excel, with a [comparison](docs/benchmark.md) you can repeat.

### Changed

- Imports clean amounts such as `1,500`, `₦1,500.00` and `(1,500)` where the table's column is a number or a rule says
  `numeric`, `integer` or `decimal`. They used to be refused, and still are with `strictNumbers()`. `1,50` and
  `1.500,00` could mean two things, so they are not cleaned.
- A formula without a saved result in an `.xlsx` file makes its row bad: "Cell C3 holds a formula without a saved
  result." It was read as an empty cell. Files written by programs often hold such formulas.
- A sheet with values in two columns of the same heading is refused, and both columns are named. The second one was
  passed on as `amount_2`, which an import that reads `amount` never saw. This also applies when only the second one has
  values. To go on as before, return `true` from `allowsRepeatedHeadings()`.
- A file without any row under its headings is `failed`, not `done`. So is a workbook in which `wantsSheet()` wants none
  of the sheets. An empty sheet beside a filled one is still fine.
- `ExcelDate::parse()` only takes dates from 1910-01-01 to 2100-12-31, whether they are numbers or text. `2025` was read
  as 17 July 1905 and the text `09/12/25` with `d/m/Y` as the year 25. A time without a date, such as `0.5`, is refused
  too. For another range, use `ExcelDate::parseBetween()`.
- `failure` never holds SQL, wherever the database error came from. It gives the first line of the database's message
  after "The database gave an error:". The log has all of it.
- `retry()` throws a `SheetloadException` when the file is no longer kept. It used to return `true`, and loading failed.
- A failed upload whose file is no longer kept can be sent again: `Sheetload::queue()` puts the file back and returns the
  same upload. It used to throw `AlreadyUploaded`.
- An exception in an import's `done()` or `failed()` goes to the log and the next file is loaded. It used to end the run,
  and the files behind it waited for the next minute.
- `XlsxReader` gives `MissingResult::Formula` for a formula without a result. This matters only if you use it directly.

## [0.2.0] - 2026-12-15

### Changed

- **A file that used to load may now stop.** A value in a column without a usable heading was left out without a word, and
  the file still finished as `done`. The file now stops at that row and names the column: "Column C holds a value but has
  no heading." A heading made only of symbols, such as `#` or `%`, counts as no heading, so a filled `#` column of serial
  numbers stops the file too. To load such files as before, override `ignoresColumnsWithoutHeading()` in the import and
  return `true`.
- In a workbook, `failure` now starts with the sheet the file stopped on: `Sheet "March": The name field is required.`
  Code that compares the whole text must be adjusted. There is no new migration.
- No-break spaces and other invisible spaces count as blank. A row that holds nothing else is passed over.

### Added

- `$this->sheetName` in an import: the sheet being read, for `map()`, `rules()` and `save()`.
- `ignoresColumnsWithoutHeading()`.

## [0.1.0] - 2026-12-15

First release.

### Added

- Loading of `.xlsx`, `.csv` and, with `phpoffice/phpspreadsheet`, `.xls` uploads in the background.
- `.xlsx` and `.csv` files are read one row at a time, so memory stays low at any size.
- Rows are saved in bulk, 1,000 at a time, in one transaction with the progress.
- No duplicates: a file is taken once, and records are skipped or updated by a unique index.
- Loading continues at the next row after a crash or a failure, with `retry()`.
- One run at a time, through a database lock that goes when the process does.
- Tested on MySQL, MariaDB, PostgreSQL and SQLite, with Laravel 12 and 13.
