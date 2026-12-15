# Changelog

All notable changes to `tekkenking/sheetload` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.4.0] - not released yet

Closes ways in which a value could be lost or misread without a word. **Files that used to load may now stop.** There is
no new migration.

### Changed

- A formula without a saved result in an `.xlsx` file makes its row bad: "Cell C3 holds a formula without a saved
  result." It was read as an empty cell. Files written by programs often hold such formulas.
- A sheet with values in two columns of the same heading is refused, and both columns are named. The second one was
  passed on as `amount_2`, which an import that reads `amount` never saw. This also applies when only the second one has
  values. To go on as before, return `true` from `allowsRepeatedHeadings()`.
- A file without any row under its headings is `failed`, not `done`. So is a workbook in which `wantsSheet()` wants none
  of the sheets. An empty sheet beside a filled one is still fine.
- `requiredHeadings()` is checked as soon as a sheet has headings, also when no rows follow.
- `ExcelDate::parse()` only takes dates from 1910-01-01 to 2100-12-31, whether they are numbers or text. `2025` was read
  as 17 July 1905 and the text `09/12/25` with `d/m/Y` as the year 25. A time without a date, such as `0.5`, is refused
  too. For another range, use `ExcelDate::parseBetween()`.
- After a part of a file was saved, `retry()` no longer counts the saved rows as bad when a rule now finds them in the
  table. Rows left out before stay on the list, also if they would be good now, because they were not loaded.
- `failure` and the list of problems never hold SQL, wherever the database error came from. They give the first line of
  the database's message after "The database gave an error:". The log has all of it.
- A `SheetloadException` with a database error behind it (its `previous`) stops the file and is logged, instead of making
  the row bad.
- `retry()` throws a `SheetloadException` when the file is no longer kept. It used to return `true`, and loading failed.
- A failed upload whose file is no longer kept can be sent again: `Sheetload::queue()` puts the file back and returns the
  same upload. It used to throw `AlreadyUploaded`.
- `XlsxReader` gives `MissingResult::Formula` for a formula without a result. This matters only if you use it directly.

### Added

- `refusesConflictingRows()`: rows with the same `uniqueBy()` columns but other values are bad, each with the row number
  of the other one.
- `allowsRepeatedHeadings()` and `ExcelDate::parseBetween()`.
- The setting `keep_failed`: days until the file of a failed upload is deleted. Off by default.

## [0.3.0] - 2026-12-15

Run `php artisan migrate` after upgrading: `sheet_uploads` gets four columns. Imports behave as before until they ask for
a check.

### Added

- `onBadRow()`: check the whole file before anything is saved, then load it only if every row is good (`OnBadRow::Refuse`),
  or leave out the bad rows (`OnBadRow::Skip`), up to `badRowLimit()` percent.
- A list of the bad rows with sheet, row, column, value and problem: `$upload->downloadProblems()`. It is deleted after
  `keep_problems` days by the new daily command `sheetload:clean`.
- `checkRows()`: check a block of rows with one query instead of one for each row.
- `requiredHeadings()`: a sheet without one of these columns is refused by name.
- `rows_checked`, `rows_bad`, `problems` and `checked_at` on an upload, and the status `checking`.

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
