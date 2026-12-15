# Changelog

All notable changes to `tekkenking/sheetload` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.3.0] - not released yet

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
