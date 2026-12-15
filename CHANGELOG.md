# Changelog

All notable changes to `tekkenking/sheetload` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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
