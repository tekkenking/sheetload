# Sheetload — Large Excel and CSV Imports for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/tekkenking/sheetload.svg?style=flat-square)](https://packagist.org/packages/tekkenking/sheetload)
[![License](https://img.shields.io/packagist/l/tekkenking/sheetload.svg?style=flat-square)](LICENSE)
[![Tests](https://github.com/tekkenking/sheetload/actions/workflows/tests.yml/badge.svg)](https://github.com/tekkenking/sheetload/actions/workflows/tests.yml)

Loads large Excel and CSV uploads into Laravel in the background.

- **Low memory.** `.xlsx` and `.csv` files are read one row at a time. An `.xlsx` file of 200,000 rows took about 65 MB.
- **Fast saving.** Rows are saved 1,000 at a time with a few large statements.
- **No duplicates.** The same file is taken once, and the same record is saved once.
- **Checked first, if you like.** The whole file is tested before anything is saved, and the bad rows come as a list to download.
- **Safe after a crash.** Loading continues at the next row.
- **One run at a time.** Overlapping runs leave at once.

Needs PHP 8.2+, Laravel 12 or 13, and MySQL/MariaDB, PostgreSQL or SQLite.

## Install

```
composer require tekkenking/sheetload
php artisan migrate
```

The package adds itself to the schedule. The server needs Laravel's usual cron line:

```
* * * * * cd /path/to/project && php artisan schedule:run >> /dev/null 2>&1
```

For old Excel files (`.xls`), also install the library that reads them. Without it, they are refused with a message that
asks for `.xlsx`.

```
composer require phpoffice/phpspreadsheet:^5.0
```

## 1. Describe the sheet

```php
namespace App\Imports;

use App\Models\Customer;
use Tekkenking\Sheetload\ExcelDate;
use Tekkenking\Sheetload\OnDuplicate;
use Tekkenking\Sheetload\SheetImport;

class ImportCustomers extends SheetImport
{
    public function model(): string
    {
        return Customer::class;
    }

    // What makes two records the same one
    public function uniqueBy(): array
    {
        return ['code'];
    }

    // Skip keeps the record that is there; Update writes the sheet's values over it
    public function onDuplicate(): OnDuplicate
    {
        return OnDuplicate::Update;
    }

    public function rules(): array
    {
        return ['code' => 'required', 'name' => 'required|max:255'];
    }

    // "Customer Code" in the sheet is $row['customer_code']. Return null to pass a row over.
    public function map(array $row): ?array
    {
        return [
            'code' => $row['customer_code'],
            'name' => $row['name'],
            'joined' => ExcelDate::parse($row['joined'], 'd/m/Y'),
        ];
    }
}
```

`uniqueBy()` needs a **unique index on exactly those columns**. The package checks for it and refuses to load without it:

```php
$table->unique('code');
```

## 2. Take the upload

```php
use Tekkenking\Sheetload\Sheetload;
use Tekkenking\Sheetload\SheetloadException;

$request->validate(['file' => 'required|file|extensions:xlsx,xls,csv']);

try {
    $upload = Sheetload::queue($request->file('file'), ImportCustomers::class, ['user_id' => auth()->id()]);
} catch (SheetloadException $e) {
    return back()->withErrors(['file' => $e->getMessage()]);
}
```

The message says what is wrong with the file: sent before (`AlreadyUploaded`), empty, protected by a password, or not what
its name says.

It returns at once. The file is loaded at the next minute. The third argument is kept on the upload; the import reads
it as `$this->upload->options['user_id']`. To take the same file again, pass `again: true`.

## 3. Show the progress

```php
use Tekkenking\Sheetload\SheetUpload;

SheetUpload::latest()->paginate();
```

| Column | Meaning |
| --- | --- |
| `status` | `waiting`, `checking`, `loading`, `done` or `failed` |
| `rows_checked`, `rows_bad` | When the file is [checked first](#check-the-file-before-loading-it): rows checked so far, and how many have problems |
| `rows_read`, `rows_added`, `rows_repeated` | Counts so far. With `Update`, repeated rows were updated. |
| `failed_row`, `failure` | Where the file stopped, and why. In a workbook, `failure` starts with the sheet: `Sheet "March": The name field is required.` |

`$upload->retry()` puts a failed file back in line. It goes on after the last block that was saved.

## Check the file before loading it

By default a file stops at its first bad row, and the blocks before it stay saved. An import can ask for a check first:

```php
use Tekkenking\Sheetload\OnBadRow;

public function onBadRow(): OnBadRow
{
    return OnBadRow::Refuse;
}
```

| | What happens |
| --- | --- |
| `OnBadRow::Stop` | The default. No check; the file stops at its first bad row. |
| `OnBadRow::Refuse` | The file is loaded only if the check finds every row good. |
| `OnBadRow::Skip` | The good rows are loaded and the bad ones left out. `badRowLimit()` can set a limit: with `5`, nothing is loaded when more than 5% are bad. A file without one good row is marked `failed`. |

The check saves no rows and, like loading, reads `.xlsx` and `.csv` one row at a time. Bad rows go to a file on the disk
as they are found, so their number makes no difference to the memory. The person gets them as a `.csv`:

```php
// in a controller, after checking that this person may see the upload
return $upload->downloadProblems() ?? abort(404);
```

| Sheet | Row | Column | Value | Problem |
| --- | --- | --- | --- | --- |
| March | 152 | amount | 12,5OO | The amount field must be a number. |

`Column` is the name `map()` gives the value.

**What makes a row bad:** a rule in `rules()`, a value without a heading, an empty `uniqueBy()` column, a problem from
`checkRows()`, or a `SheetloadException` thrown in `map()`. Any other exception, such as a lost connection, says nothing
about the row: it stops the file and goes to the log.

**Questions to the database.** The rule `exists` asks once for every row. `checkRows()` gets a whole block, so one query
does. It works without a check too.

```php
/** @param array<int, array<string, mixed>> $rows row number => what map() returned */
public function checkRows(array $rows): array
{
    $known = Member::whereIn('number', array_column($rows, 'member_number'))->pluck('number')->flip();

    return array_map(
        fn (array $row) => ['member_number' => 'There is no member with this number.'],
        array_filter($rows, fn (array $row) => ! isset($known[$row['member_number']])),
    );      // row number => problem, or row number => [column => problem]
}
```

**Columns a sheet must have.** With or without a check, a file whose sheet lacks one stops there: `The column "Amount" is missing.`

```php
public function requiredHeadings(): array
{
    return ['Member Number', 'Amount'];
}
```

Good to know:

- The file is read twice, so it takes longer.
- `map()` runs twice for each row. It must not save anything itself.
- Rows that go bad between the check and the load stop the file. They are never left out without being on the list.
- A file with more problems than `problems_listed` is not loaded.
- The check knows your rules, not the database's: a text too long for its column is still refused while loading.
- The list holds people's data. It is kept on the upload's disk and deleted after `keep_problems` days.

## Every value needs a heading

A value in a column without a heading never reaches `map()`. So that it is not lost unseen, the file stops at that row:

- `Column C holds a value but has no heading.`
- `Column C holds a value but its heading "#" cannot be used. Give it a name in plain letters or numbers.`

This also catches a `.csv` amount such as `1,500` that was written without quotation marks and split in two. Columns that
hold nothing but spaces, and extra separators at the end of a `.csv` row, are no problem. Rows above the headings are not
looked at.

If your sheets have notes beside the table, let the import pass over them:

```php
public function ignoresColumnsWithoutHeading(): bool
{
    return true;
}
```

## Kinds of file

| | `.xlsx` | `.csv` | `.xls` |
| --- | --- | --- | --- |
| Extra library | No | No | `phpoffice/phpspreadsheet` |
| Read row by row | Yes | Yes | No, 5,000 rows at a time |
| Largest size tried | 200,000 rows, about 65 MB of memory (with saving) | 1,500,000 rows, 24 MB (reading only) | 65,536 rows, the format's limit, 309 MB (reading only) |
| Dates | Numbers | Text, as typed | Numbers |

The content decides the kind, so an `.xlsx` file named `.xls` still loads. A web page or text file named `.xls`, which
some systems export, is refused.

**CSV files**

- The separator (comma, semicolon, tab or `|`) and Unicode encodings are found out from the file. Other text is taken as
  Windows-1252. To set either yourself, override `csvSeparator()` or `csvEncoding()`.
- Every value is text, so codes and phone numbers keep their leading zeros. An empty field is `null`.
- Do not open and save a `.csv` in Excel before sending it: Excel can drop leading zeros and cuts off rows after 1,048,576.
- Give `ExcelDate::parse()` the format the file uses, for example `'d/m/Y'`.
- If a quotation mark is never closed, the file stops at that row.
- A `.csv` that was cut off cannot be told from a complete one. Compare `rows_read` with what you expect.

## How duplicates are avoided

| Case | Protection |
| --- | --- |
| The same file is sent twice | The file's content is fingerprinted, so a new name makes no difference |
| A record is repeated in a sheet, or already in the table | `uniqueBy()` and the database's unique index |
| The server stops halfway | Rows and progress are saved in one transaction |
| Two runs start together | A database lock, and a check of the progress before each block is saved |

Without `uniqueBy()`, only the first, third and fourth apply: rows repeated in the sheets are all added.

## Other things an import can do

| Method | Use |
| --- | --- |
| `headingRow()` | The headings are not in row 1 |
| `wantsSheet($name)` | Load only some sheets. All are loaded by default. Not asked for `.csv`. |
| `onBadRow()`, `badRowLimit()`, `checkRows()`, `requiredHeadings()` | [Check the file before loading it](#check-the-file-before-loading-it) |
| `ignoresColumnsWithoutHeading()` | Pass over values in columns without a heading instead of stopping the file |
| `save($rows)` | Save in your own way, e.g. to several tables. It receives a block of mapped rows, each under its row number, and returns `['added' => n, 'repeated' => n]`. |
| `done()`, `failed()` | Notify someone, clear a cache |

`$this->sheetName` is the sheet being read, in `map()`, `rules()` and `save()`. A block never holds rows of two sheets, so
the sheet name and the row number together point to one row of the file. For `.csv` it is an empty string.

## Settings

`php artisan vendor:publish --tag=sheetload-config`

| Setting | Default | |
| --- | --- | --- |
| `block` | 1000 | Rows saved together |
| `memory` | 512M | PHP memory for one run |
| `attempts` | 3 | A file that kills its run this many times without progress is marked failed |
| `disk`, `folder` | `local`, `sheetload` | Where uploads are kept. Use a private disk. |
| `delete_when_done` | false | Delete a file once it is loaded |
| `keep_problems` | 30 | Days a list of bad rows is kept. `null` keeps it. |
| `problems_listed` | 50000 | Problems written to one list |
| `schedule` | true | Turn off to schedule `sheetload:run` (every minute) and `sheetload:clean` (daily) yourself |
| `connection` | null | Connection of the uploads table; the models must use the same one |

After changing settings on a server: `php artisan optimize`.

## Good to know

- Unless the file is checked first, a bad row stops it at that block. Earlier blocks stay saved, and the next file is loaded.
- Rows are saved in bulk, so model events (`created`, `saved`) and observers do not run. Casts and mutators do.
- Dates are numbers in Excel files. Always read them with `ExcelDate::parse()`. Workbooks using the old 1904 date system are not adjusted.
- On MySQL, `Update` also applies when a row matches another unique index of the table.
- PHP's upload limits still apply: `upload_max_filesize`, `post_max_size`, and the web server's own limit.

## Tests

`composer install && vendor/bin/phpunit`. They run on SQLite; `tests/TestCase.php` explains how to run them on MySQL, MariaDB or PostgreSQL.

## License

MIT. See [LICENSE](LICENSE).
