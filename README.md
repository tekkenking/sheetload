# Sheetload — Large Excel and CSV Imports for Laravel

[![Latest Version](https://img.shields.io/github/v/release/tekkenking/sheetload?style=flat-square)](https://github.com/tekkenking/sheetload/releases)
[![License](https://img.shields.io/github/license/tekkenking/sheetload?style=flat-square)](LICENSE)
[![Tests](https://github.com/tekkenking/sheetload/actions/workflows/tests.yml/badge.svg)](https://github.com/tekkenking/sheetload/actions/workflows/tests.yml)

Load large `.xlsx`, `.csv` and `.xls` uploads in the background, without filling the memory or saving a record twice.

```php
$upload = Sheetload::queue($request->file('file'), ImportPayments::class);

$upload->refresh()->status;   // waiting, checking, loading, done or failed
```

## Features

- **Low memory**: 200,000 rows in about 54 MB.
- **Fast**: rows are saved 1,000 at a time.
- **Checked first**, if you want: nothing is saved until the whole file is tested.
- **A list of bad rows** to download, with the row, the value and the problem.
- **No duplicates**: neither the same file nor the same record.
- **Safe after a crash**: it goes on at the next row.

## Contents

- [Installation](#installation)
- [Quick Start](#quick-start)
- [Validation Rules](#validation-rules)
- [Bad Rows](#bad-rows)
- [Duplicates](#duplicates)
- [Reading the Sheet](#reading-the-sheet)
- [Saving and Notifying](#saving-and-notifying)
- [Following an Upload](#following-an-upload)
- [File Types](#file-types)
- [All Import Methods](#all-import-methods)
- [Configuration](#configuration)
- [Troubleshooting](#troubleshooting)

---

## Installation

Needs PHP 8.2+, Laravel 12 or 13, and MySQL, MariaDB, PostgreSQL or SQLite.

```bash
composer config repositories.sheetload vcs https://github.com/tekkenking/sheetload
composer require tekkenking/sheetload
php artisan migrate
```

For old `.xls` files, also:

```bash
composer require phpoffice/phpspreadsheet:^5.0
```

Files are loaded by Laravel's scheduler, so the server needs its usual cron line:

```
* * * * * cd /path/to/project && php artisan schedule:run >> /dev/null 2>&1
```

---

## Quick Start

The examples on this page load this sheet:

| Reference | Member Number | Amount | Paid On | Method |
| --- | --- | --- | --- | --- |
| PAY-0001 | SAV-00123 | 5000 | 09/12/2025 | transfer |
| PAY-0002 | SAV-00124 | 2500.50 | 10/12/2025 | cash |

**1. Describe the sheet**

```php
namespace App\Imports;

use App\Models\Payment;
use Tekkenking\Sheetload\ExcelDate;
use Tekkenking\Sheetload\SheetImport;

class ImportPayments extends SheetImport
{
    public function model(): string
    {
        return Payment::class;
    }

    // one row of the sheet => the columns of your table
    public function map(array $row): ?array
    {
        return [
            'reference' => $row['reference'],
            'member_number' => $row['member_number'],
            'amount' => $row['amount'],
            'paid_on' => ExcelDate::parse($row['paid_on'], 'd/m/Y'),
            'method' => $row['method'],
        ];
    }

    public function rules(): array
    {
        return [
            'reference' => 'required',
            'amount' => 'required|numeric|min:1',
        ];
    }

    // needs a unique index: $table->unique('reference')
    public function uniqueBy(): array
    {
        return ['reference'];
    }
}
```

**2. Take the upload**

```php
use Tekkenking\Sheetload\Sheetload;
use Tekkenking\Sheetload\SheetloadException;

$request->validate(['file' => 'required|file|extensions:xlsx,xls,csv']);

try {
    $upload = Sheetload::queue($request->file('file'), ImportPayments::class);
} catch (SheetloadException $e) {
    return back()->withErrors(['file' => $e->getMessage()]);   // empty, sent before, locked by a password…
}
```

**3. Show how it went**

```php
$upload->status;        // 'done'
$upload->rows_added;    // 2
$upload->failure;       // null, or why it stopped
```

---

## Validation Rules

Use any of these together.

| To check | Use |
| --- | --- |
| [A value](#check-a-value) | `rules()` |
| [That a column is there](#check-that-a-column-is-there) | `requiredHeadings()` |
| [Against the database](#check-against-the-database) | `checkRows()` |
| [Anything else](#check-anything-else) | throw a `SheetloadException` in `map()` |
| [Two rows that disagree](#check-for-rows-that-disagree) | `refusesConflictingRows()` |
| [Values that would be lost](#values-that-would-be-lost) | always on |

What happens to a bad row is up to you: see [Bad Rows](#bad-rows).

### Check a value

`rules()` takes [Laravel's validation rules](https://laravel.com/docs/validation#available-validation-rules). They are
applied to what `map()` returns, so use your column names, not the headings.

```php
use Illuminate\Validation\Rule;

public function rules(): array
{
    return [
        'reference' => 'required|max:20',
        'member_number' => ['required', 'regex:/^SAV-\d{5}$/'],
        'amount' => 'required|numeric|min:1|decimal:0,2',
        'paid_on' => 'required|before_or_equal:today',
        'method' => ['required', Rule::in(['cash', 'transfer'])],
    ];
}
```

The rules you will need most:

| To require | Rule | Refused | Message |
| --- | --- | --- | --- |
| A value | `required` | *(empty)* | The amount field is required. |
| A number | `numeric` | `1,500` | The amount field must be a number. |
| A whole number | `integer` | `3.5` | The amount field must be an integer. |
| A smallest amount | `numeric\|min:1` | `0` | The amount field must be at least 1. |
| Two decimals at most | `decimal:0,2` | `1.555` | The amount field must have 0-2 decimal places. |
| A longest text | `max:20` | 21 letters | The reference field must not be greater than 20 characters. |
| One of a list | `in:cash,transfer` | `cheque` | The selected method is invalid. |
| A pattern | `regex:/^SAV-\d{5}$/` | `SAV-12` | The member number field format is invalid. |
| An exact number of digits | `digits:11` | `0803123456` | The phone field must be 11 digits. |
| An email, if there is one | `nullable\|email` | `ade@` | The email field must be a valid email address. |
| No date in the future | `before_or_equal:today` | `09/12/2099` | The paid on field must be a date before or equal to today. |

Three to avoid:

| Rule | Why | Instead |
| --- | --- | --- |
| `unique` | A record loaded before would count as bad | [`uniqueBy()`](#duplicates) |
| `exists` | It asks the database once for every row | [`checkRows()`](#check-against-the-database) |
| `string` | Excel stores a code like `1001` as a number, which is refused | `required` or `max` |

### Check that a column is there

```php
public function requiredHeadings(): array
{
    return ['Reference', 'Member Number', 'Amount'];
}
```

> The column "Amount" is missing.

### Check against the database

`checkRows()` gets a whole block of rows, so one query does for 1,000 rows. Return only the bad ones.

```php
public function checkRows(array $rows): array
{
    $known = Member::whereIn('number', array_column($rows, 'member_number'))->pluck('number')->all();
    $bad = [];

    foreach ($rows as $number => $row) {
        if (! in_array($row['member_number'], $known)) {
            $bad[$number] = ['member_number' => 'There is no member with this number.'];
        }
    }

    return $bad;   // row number => [column => problem]
}
```

To refuse records that are already in the table, remember the ones you have met in the file as well, in a property of the
import. Otherwise a record that is twice in the file is only found while loading, with a part of it saved.

### Check anything else

Throw a `SheetloadException` in `map()`. Its message is what the person sees.

```php
public function map(array $row): ?array
{
    if ($row['method'] === 'cash' && $row['amount'] > 50000) {
        throw new SheetloadException('Cash payments may not be above 50,000.');
    }

    return [/* … */];
}
```

Any other exception, and any database error, is not the row's fault: it stops the file and goes to your log. The person
sees the database's short message, never the SQL or its values.

### Check for rows that disagree

Two rows with the same reference but different amounts: which one is right? By default one is kept and the other counted
as repeated. To make both bad instead:

```php
public function refusesConflictingRows(): bool
{
    return true;   // needs uniqueBy(), and OnBadRow::Refuse or Skip
}
```

> Row 847 has the same reference but other values.

Rows that are the same in everything `map()` returns are still only repeated. Keys are compared letter by letter: if your
database takes `pay-1` and `PAY-1` for the same, use `strtoupper()` in `map()`.

### Values that would be lost

These are always checked:

| Message | What it does | To allow it |
| --- | --- | --- |
| Column F holds a value but has no heading. | Makes the row bad | `ignoresColumnsWithoutHeading()` |
| Columns C and E have the same heading, "Amount". | Refuses the file | `allowsRepeatedHeadings()` |
| Cell C3 holds a formula without a saved result. | Makes the row bad | Open the file in Excel and save it |

Blank columns are fine. To allow one:

```php
// there are notes beside the table
public function ignoresColumnsWithoutHeading(): bool
{
    return true;
}

// the second "Amount" arrives as $row['amount_2']
public function allowsRepeatedHeadings(): bool
{
    return true;
}
```

---

## Bad Rows

Choose what one bad row does to the file:

| | Checks the whole file first | The good rows |
| --- | --- | --- |
| `OnBadRow::Stop` (default) | No | Loaded up to the block with the bad row |
| `OnBadRow::Refuse` | Yes | Not loaded: all or nothing |
| `OnBadRow::Skip` | Yes | All loaded |

### All or nothing

Best for money and stock.

```php
use Tekkenking\Sheetload\OnBadRow;

public function onBadRow(): OnBadRow
{
    return OnBadRow::Refuse;
}
```

> 60 of 10,000 rows have problems. Nothing was loaded. The first is in row 152: The amount field must be a number.

### Load the good rows

```php
public function onBadRow(): OnBadRow
{
    return OnBadRow::Skip;
}

// more than 5% bad is probably the wrong file: load nothing
public function badRowLimit(): ?float
{
    return 5;
}
```

### Download the list

`Refuse` and `Skip` make a `.csv` of every problem:

| Sheet | Row | Column | Value | Problem |
| --- | --- | --- | --- | --- |
| March | 152 | amount | 1,500 | The amount field must be a number. |
| March | 847 | member_number | SAV-99999 | There is no member with this number. |

```php
public function problems(SheetUpload $upload)
{
    // check here that this person may see it

    return $upload->downloadProblems() ?? abort(404);
}
```

It holds people's data, so it stays on the upload's disk and is deleted after 30 days.

### Before you turn the check on

- `map()` runs twice for each row: it must not save anything itself.
- It takes longer, because the file is read twice: 30 seconds instead of 18 for 200,000 rows.
- A file with more than 50,000 problems is not loaded.
- A file that is tried again after a part of it was saved is checked again too. The rows saved before are not counted as
  bad, even if a rule now finds them in the table. Rows left out before stay on the list.

---

## Duplicates

### The same record

Say what makes two rows the same record, and add a unique index on exactly those columns:

```php
public function uniqueBy(): array
{
    return ['reference'];
}
```

```php
$table->unique('reference');   // in a migration
```

Then choose what a repeated record does:

```php
use Tekkenking\Sheetload\OnDuplicate;

public function onDuplicate(): OnDuplicate
{
    return OnDuplicate::Update;   // the sheet's values win. Default: Skip, the first record stays
}
```

Two columns together work too: `['member_number', 'paid_on']` with `$table->unique(['member_number', 'paid_on'])`.

Without `uniqueBy()`, every row is added.

### The same file

A file is taken once, even under a new name. To take it again:

```php
use Tekkenking\Sheetload\AlreadyUploaded;

try {
    $upload = Sheetload::queue($file, ImportPayments::class);
} catch (AlreadyUploaded $e) {
    $e->upload;   // the first one
}

$upload = Sheetload::queue($file, ImportPayments::class, again: true);
```

---

## Reading the Sheet

### Headings

A heading becomes a key in small letters with underscores:

| In the sheet | In `map()` |
| --- | --- |
| `Member Number` | `$row['member_number']` |
| `AMOUNT (NGN)` | `$row['amount_ngn']` |

```php
public function headingRow(): int
{
    return 3;   // when the headings are not in row 1
}
```

### Dates

Excel stores a date as a number, a `.csv` as text. `ExcelDate` reads both. Name the formats you accept for text:

```php
'paid_on' => ExcelDate::parse($row['paid_on'], 'd/m/Y', 'Y-m-d'),
```

> "31/02/2026" is not a date (d/m/Y or Y-m-d).

Only dates from 1910 to 2100 are taken. Otherwise a year typed as a number, `2025`, would be read as 17 July 1905, and
`09/12/25` as the year 25.

> "2025" is not a date between 1910-01-01 and 2100-12-31.

For another range, give the first and the last day:

```php
'paid_on' => ExcelDate::parseBetween('2020-01-01', '2025-12-31', $row['paid_on'], 'd/m/Y'),
```

### Passing a row over

Return `null`:

```php
if ($row['reference'] === 'TOTAL') {
    return null;
}
```

### Several sheets

All sheets are loaded. To choose, and to know which one a row is on:

```php
public function wantsSheet(string $name): bool
{
    return $name !== 'Notes';
}

public function map(array $row): ?array
{
    return ['month' => $this->sheetName /* … */];   // '' for a .csv
}
```

### Your own data

```php
Sheetload::queue($file, ImportPayments::class, ['user_id' => auth()->id()]);

$this->upload->options['user_id'];   // in the import
```

### CSV

The separator and the encoding are found out from the file. To set them yourself:

```php
public function csvSeparator(): ?string
{
    return ';';
}

public function csvEncoding(): string
{
    return 'ISO-8859-1';   // for text that is not Unicode. Default: Windows-1252
}
```

---

## Saving and Notifying

### When it ends

```php
public function done(): void
{
    User::find($this->upload->options['user_id'])->notify(new ImportDone($this->upload));
}

public function failed(): void
{
    User::find($this->upload->options['user_id'])->notify(new ImportFailed($this->upload));
}
```

### Saving in your own way

`save()` gets a block of rows, each under its row number. It runs in a transaction with the progress.

```php
public function save(array $rows): array
{
    foreach ($rows as $number => $row) {
        StagedPayment::create([...$row, 'sheet' => $this->sheetName, 'row' => $number]);
    }

    return ['added' => count($rows), 'repeated' => 0];
}
```

The built-in `save()` works in bulk: casts and mutators run, but model events and observers do not.

---

## Following an Upload

`SheetUpload` is a normal Eloquent model:

```php
use Tekkenking\Sheetload\SheetUpload;

SheetUpload::where('import', ImportPayments::class)->latest()->paginate();
```

| Column | Meaning |
| --- | --- |
| `name` | The file's own name |
| `status` | `waiting`, `checking`, `loading`, `done` or `failed` |
| `rows_checked`, `rows_bad` | From the check, when there is one |
| `rows_read`, `rows_added`, `rows_repeated` | From loading |
| `failed_row`, `failure` | Where it stopped and why, e.g. `Sheet "March": The amount field is required.` |

```php
$upload->retry();   // puts a failed file back in line; rows already saved are not loaded again
```

Failed files are kept for this. To have them deleted after some days, set `keep_failed`. `retry()` then throws a
`SheetloadException`:

> The file is no longer kept on the server. Send it again.

When the same file is sent again, it goes on as the same upload, where it was.

---

## File Types

| | `.xlsx` | `.csv` | `.xls` |
| --- | --- | --- | --- |
| Extra library | No | No | `phpoffice/phpspreadsheet` |
| Read | Row by row | Row by row | 5,000 rows at a time |
| Largest tried | 200,000 rows, 54 MB | 1,500,000 rows, 24 MB (reading only) | 65,535 rows, 158 MB |
| Numbers | Numbers | Text | Numbers |
| Codes like `00123` | Kept, if the cell is text | Kept | Kept, if the cell is text |
| Formula never worked out | Makes the row bad | | Read as `0`: the format cannot say it has no result |

The content decides the type, not the name. A web page saved as `.xls` is refused.

---

## All Import Methods

Only `model()` and `map()` are required.

| Method | Default | Use |
| --- | --- | --- |
| `model()` | | The model to save to |
| `map($row)` | | A row of the sheet => your columns, or `null` to pass it over |
| `rules()` | `[]` | [Check a value](#check-a-value) |
| `requiredHeadings()` | `[]` | [Check that a column is there](#check-that-a-column-is-there) |
| `checkRows($rows)` | `[]` | [Check against the database](#check-against-the-database) |
| `refusesConflictingRows()` | `false` | [Two rows that disagree](#check-for-rows-that-disagree) |
| `ignoresColumnsWithoutHeading()` | `false` | [Allow values without a heading](#values-that-would-be-lost) |
| `allowsRepeatedHeadings()` | `false` | [Allow two columns with one heading](#values-that-would-be-lost) |
| `onBadRow()` | `OnBadRow::Stop` | [Stop, refuse or skip](#bad-rows) |
| `badRowLimit()` | `null` | [Percentage of bad rows allowed](#load-the-good-rows) |
| `uniqueBy()` | `[]` | [What makes a record the same](#the-same-record) |
| `onDuplicate()` | `OnDuplicate::Skip` | [Skip or update it](#the-same-record) |
| `headingRow()` | `1` | [The row with the headings](#headings) |
| `wantsSheet($name)` | `true` | [Choose the sheets](#several-sheets) |
| `csvSeparator()` | `null` | [Set the separator](#csv) |
| `csvEncoding()` | `'Windows-1252'` | [Set the encoding](#csv) |
| `save($rows)` | bulk save | [Save in your own way](#saving-in-your-own-way) |
| `done()`, `failed()` | | [Notify someone](#when-it-ends) |

---

## Configuration

```bash
php artisan vendor:publish --tag=sheetload-config
```

| Setting | Default | |
| --- | --- | --- |
| `disk`, `folder` | `local`, `sheetload` | Where files are kept. Use a private disk. |
| `delete_when_done` | `false` | Delete a file once it is loaded |
| `block` | `1000` | Rows saved together |
| `memory` | `512M` | PHP memory for one run |
| `attempts` | `3` | Runs that may die on a file before it is marked failed |
| `keep_failed` | `null` | Days the file of a failed upload is kept. `null`: for ever |
| `keep_problems` | `30` | Days a list of bad rows is kept. `null`: for ever |
| `problems_listed` | `50000` | Problems on one list |
| `schedule` | `true` | `false` to schedule the two commands yourself |
| `connection` | `null` | Connection of the uploads table. Your models must use the same one. |

| Command | Scheduled | |
| --- | --- | --- |
| `sheetload:run` | Every minute | Loads the files that wait, one after another |
| `sheetload:clean` | Daily | Deletes old lists of bad rows, and old failed files if `keep_failed` is set |

After changing settings on a server, run `php artisan optimize`.

---

## Troubleshooting

| You see | Do |
| --- | --- |
| The file stays `waiting` | Check the cron line, or run `php artisan sheetload:run` |
| `needs a unique index on (reference)` | Add `$table->unique('reference')` in a migration |
| `Column F holds a value but has no heading` | Give the column a heading. In a `.csv`, look for an amount like `1,500` without quotation marks. |
| `holds a formula without a saved result` | The file was made by a program, not by Excel. Open it in Excel, save it and send it again. |
| `The file has no rows to load` | Nothing stands under the headings. Is it the right file, and is `headingRow()` right? |
| `Loading was cut short 3 times` | Look for a server that restarts or runs out of memory, then `$upload->retry()` |
| A large file is refused on upload | Raise `upload_max_filesize` and `post_max_size` in PHP, and your web server's limit |
| A date is a number like `46000` | Read it with `ExcelDate::parse()`. Workbooks on the old 1904 date system are not supported. |
| Codes in a `.csv` lost their zeros | It was opened and saved in Excel. Export it again and send it as it is. |

## Tests

```bash
composer install && vendor/bin/phpunit
```

They run on SQLite. [tests/TestCase.php](tests/TestCase.php) explains MySQL, MariaDB and PostgreSQL.

## License

MIT. See [LICENSE](LICENSE).
