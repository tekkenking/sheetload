# Changelog

All notable changes to `tekkenking/sheetload` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.2.0] - not released yet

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
