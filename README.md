# Sheetload — Large Excel and CSV Imports and Exports for Laravel

[![Latest Version](https://img.shields.io/github/v/release/tekkenking/sheetload?style=flat-square)](https://github.com/tekkenking/sheetload/releases)
[![License](https://img.shields.io/github/license/tekkenking/sheetload?style=flat-square)](LICENSE)
[![Tests](https://github.com/tekkenking/sheetload/actions/workflows/tests.yml/badge.svg)](https://github.com/tekkenking/sheetload/actions/workflows/tests.yml)

Load large `.xlsx`, `.csv` and `.xls` uploads in the background, without filling the memory or saving a record twice.
Write large `.xlsx` and `.csv` exports the same way.

```php
$upload = Sheetload::queue($request->file('file'), ImportPayments::class);

$upload->refresh()->status;   // waiting, checking, loading, done or failed

$download = Sheetload::export(ExportPayments::class, 'Payments.xlsx');
```

## Features

- **Low memory**: 80 MB for 50,000 rows, 86 MB for 200,000.
- **Fast**: rows are saved 1,000 at a time.
- **Checked first**, if you want: nothing is saved until the whole file is tested.
- **A list of bad rows** to download, with the row, the value and the problem.
- **No duplicates**: neither the same file nor the same record.
- **Safe after a crash**: it goes on at the next row.
- **Exports** of any size: 84 MB for 1,100,000 rows.
- **Events** for every step, to notify, show progress or start what comes next.

## Sheetload or Laravel Excel?

[Laravel Excel](https://laravel-excel.com) and [PhpSpreadsheet](https://phpspreadsheet.readthedocs.io), which it is
built on, do nearly everything with spreadsheets. Sheetload does one thing: it moves large files in and out safely.

| You want to | Use |
| --- | --- |
| Load tens or hundreds of thousands of rows | **Sheetload** |
| Let many people upload on a server with little memory | **Sheetload** |
| Load money or stock, where no value may be lost or counted twice | **Sheetload** |
| Give people a list of the rows to correct | **Sheetload** |
| Export tens or hundreds of thousands of rows | **Sheetload** |
| Export a small report with styles, totals or several sheets | Laravel Excel |
| Load a small file and use the rows in the same request | Laravel Excel |
| Read `.ods`, or many other formats | Laravel Excel |
| Work with styles, charts or formulas, or edit a workbook | PhpSpreadsheet |

They work side by side: Laravel Excel for your small, styled files, Sheetload for the large ones.

**Why not Laravel Excel for large files too?** It can, with chunks, but it opens the workbook again for every chunk.
Sheetload goes through the file once, row by row. The same file, rules and table:

| 50,000 rows, `.xlsx` | Memory | Time |
| --- | --- | --- |
| Sheetload | 80 MB | 13 s |
| Laravel Excel, chunks of 10,000 | 642 MB | 28 s |
| Laravel Excel, chunks of 1,000 | 618 MB | 128 s |

For an export, Laravel Excel holds the whole workbook until it is saved. Sheetload writes each row to the disk:

| `.xlsx` export | Memory | Time |
| --- | --- | --- |
| Sheetload, 200,000 rows | 76 MB | 12 s |
| Laravel Excel, 200,000 rows | 800 MB | 44 s |

[How this was measured](docs/benchmark.md)

## Contents

- [Installation](#installation)
- [Quick Start](#quick-start)
- [Validation Rules](#validation-rules)
- [Bad Rows](#bad-rows)
- [Duplicates](#duplicates)
- [Reading the Sheet](#reading-the-sheet)
- [Exporting](#exporting)
- [Events](#events)
- [Saving in Your Own Way](#saving-in-your-own-way)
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

Files are loaded and written by Laravel's scheduler, so the server needs its usual cron line:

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
| A number | `numeric` | `N/A` | The amount field must be a number. |
| A whole number | `integer` | `3.5` | The amount field must be an integer. |
| A smallest amount | `numeric\|min:1` | `0` | The amount field must be at least 1. |
| Two decimals at most | `decimal:0,2` | `1.555` | The amount field must have 0-2 decimal places. |
| A longest text | `max:20` | 21 letters | The reference field must not be greater than 20 characters. |
| One of a list | `in:cash,transfer` | `cheque` | The selected method is invalid. |
| A pattern | `regex:/^SAV-\d{5}$/` | `SAV-12` | The member number field format is invalid. |
| An exact number of digits | `digits:11` | `0803123456` | The phone field must be 11 digits. |
| An email, if there is one | `nullable\|email` | `ade@` | The email field must be a valid email address. |
| No date in the future | `before_or_equal:today` | `09/12/2099` | The paid on field must be a date before or equal to today. |

All other Laravel rules work too. For three of them, large files have something better:

| Instead of | Use | What you gain |
| --- | --- | --- |
| `unique` | [`uniqueBy()`](#duplicates) | A repeated record is skipped or updated, not refused |
| `exists` | [`checkRows()`](#check-against-the-database) | One query for 1,000 rows, not 1,000 queries |
| `string` | `required` or `max:20` | Codes that Excel keeps as numbers, such as `1001`, pass too |

### Amounts like 1,500

They are cleaned by themselves, before the rules are applied, where the table's column is a number or a rule says
`numeric`, `integer` or `decimal`:

| In the sheet | Saved as |
| --- | --- |
| `1,500`, `1 500`, `₦1,500.00`, `NGN 1,500` | `1500` |
| `-1,500`, `(1,500)` | `-1500` |
| `1,50`, `1.500,00`, `12,5OO` | Not guessed: your rules refuse it |
| `JAN 2025`, `PEF 001` | Not an amount: your rules refuse it |

Any currency sign may stand beside the amount, or a real currency code such as `NGN` or `USD`. Add your own, or list only
those you use, in `config/sheetload.php`:

```php
'currencies' => [...Number::CURRENCIES, 'GHC'],
```

To refuse such amounts instead, and take only plain numbers:

```php
public function strictNumbers(): bool
{
    return true;
}
```

> "1,500" is not a plain number.

To compare or add up in `map()`, where `$row` still holds the text, use `Number`:

```php
use Tekkenking\Sheetload\Number;

$total = Number::parse($row['amount']) + Number::parse($row['fee']);
```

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
    if ($row['method'] === 'cash' && Number::parse($row['amount']) > 50000) {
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

Rows that are the same in everything `map()` returns are still only repeated. An object, such as a money object, is
compared by what your model's cast stores of it. If that cannot be compared, as with an encrypted cast, the file stops and
says which column. Keys are compared letter by letter: if your
database takes `pay-1` and `PAY-1` for the same, use `strtoupper()` in `map()`.

### Values that would be lost

These are always checked:

| Message | What it does | To allow it |
| --- | --- | --- |
| Column F holds a value but has no heading. | Makes the row bad | `ignoresColumnsWithoutHeading()` |
| Columns C and E have the same heading, "Amount". | Refuses the file | `allowsRepeatedHeadings()` |
| Cell C3 holds a formula without a saved result. | Makes the row bad | Open the file in Excel and save it |
| This workbook counts its dates from 1904. | Refuses the file | [Change its dates](#dates-from-1904) |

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
| March | 152 | amount | 1,50 | The amount field must be a number. |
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

#### Dates from 1904

Some workbooks made on older Macs count days from 1904, not 1900. The same number would be a date four years too early,
and a cell does not say whether its number is a date, so the file is refused. To change it in Excel:

1. Turn off "Use 1904 date system" (Windows: **File, Options, Advanced**. Mac: **Settings, Calculation**). Every date
   moves back by 1,462 days.
2. Type `1462` in an empty cell and copy it. Select the dates, then **Paste Special**, **Values** and **Add**.
3. Check a few dates, clear the cell with `1462`, save and send the file again.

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

## Exporting

**1. Say what to export**

```php
namespace App\Exports;

use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tekkenking\Sheetload\SheetExport;

class ExportPayments extends SheetExport
{
    public function query(): Builder
    {
        return Payment::query()->with('member')->where('method', $this->download->options['method']);
    }

    public function headings(): array
    {
        return ['Reference', 'Member', 'Amount', 'Paid On'];
    }

    // one record => the cells of its row. Return null to pass it over.
    public function map(Model $payment): ?array
    {
        return [$payment->reference, $payment->member->name, $payment->amount, $payment->paid_on];
    }

    // the columns Excel must be able to add up
    public function numbers(): array
    {
        return ['Amount'];
    }
}
```

**2. Ask for it**

```php
$download = Sheetload::export(ExportPayments::class, 'Payments.xlsx', ['method' => 'cash']);   // or 'Payments.csv'
```

**3. Give the file**

```php
public function show(SheetDownload $download)
{
    // check here that this person may have it

    return $download->download() ?? back()->with('status', 'Being written: '.$download->percent().'%');
}
```

The export holds what `query()` gives, nothing else. It is written in the background, so pass on what the query needs from
the request, such as a month or a branch, as the third argument. The file is deleted after 7 days (`keep_exports`).

### Numbers

Laravel gives a decimal column as text, `"5000.50"`, and Excel does not add up text. Name such columns in `numbers()`, and
their texts are written as numbers:

```php
public function numbers(): array
{
    return ['Amount', 'Fee'];   // as in headings(). Default: none
}
```

[Amounts like `1,500`](#amounts-like-1500) are cleaned as in an import, and `strictNumbers()` refuses them here too. Leave out codes: `00123` would become `123`. A text that could mean two things, such as `1,50` or `1.500,00`, or that is
no number at all, stops the export, so that no total is wrong unseen:

> "1,50" under "Amount" is not clearly a number.

### What ends up in a cell

| PHP | `.xlsx` | `.csv` |
| --- | --- | --- |
| `5000.5` | A number | `5000.5` |
| `'00123'`, `'5000.50'` | Text, as it is. A number, if the column is in [`numbers()`](#numbers). | `00123`, `5000.50` |
| A date, such as a `date` or `datetime` cast | A real date | `2025-12-09` or `2025-12-09 18:30:00` |
| `true` | `TRUE` | `1` |
| `'=1+2'` | Text, never a formula | `'=1+2`, so that Excel does not run it |
| A number of more than 15 digits | Text: Excel would change its last digits | As it is |

### The query

- Records are read in the order of their key, so changes meanwhile neither repeat nor lose one. An `orderBy()` or
  `limit()` in the query is refused.
- Records added after the export started are left out.
- Use `with()` and `whereHas()` where you can. A join that gives a record twice is refused.
- With a join, select the columns by name. Both tables have an `id`, and the last one selected takes the place of the
  other, so a record with another table's `id` is refused:

```php
return Payment::query()
    ->join('members', 'members.id', '=', 'payments.member_id')
    ->select('payments.*', 'members.name as member_name');
```

### More than a sheet holds

An Excel sheet ends at 1,048,576 rows. The export goes on in "Sheet1 2", with the headings again. A `.csv` has no limit, but
Excel does not show more rows than that.

### Other settings

```php
public function sheetName(): string
{
    return 'Payments';
}

public function dateFormat(): string
{
    return 'dd/mm/yyyy';   // in .xlsx, as Excel writes it. Default: yyyy-mm-dd
}

public function csvSeparator(): string
{
    return ';';
}

public function csvForExcel(): bool
{
    return false;   // the .csv is for another program: no Unicode mark, and no ' before a formula
}
```

`done()` and `failed()` work as in an import, with `$this->download`.

### Following an export

`SheetDownload` is an Eloquent model:

| Column | Meaning |
| --- | --- |
| `status` | `waiting`, `writing`, `done` or `failed` |
| `rows_total`, `rows_read`, `rows_written` | Counts so far. `percent()` works it out. |
| `failure` | Why it stopped. `$download->retry()` starts it again. |

Imports and exports do not wait for each other.

---

## Events

Listen to them like any Laravel event. They are in `Tekkenking\Sheetload\Events`.

| Event | When |
| --- | --- |
| `FileQueued` | A file was put in line, also by `retry()` |
| `FileChecked` | The whole file was checked. See `rows_checked` and `rows_bad`. |
| `BlockSaved` | A block of rows was saved. Also has `$read`, `$added` and `$repeated` for the block. |
| `FileLoaded` | The file is done |
| `FileFailed` | The file stopped. See `$upload->failure`. |
| `ExportQueued` | An export was put in line, also by `retry()` |
| `ExportReady` | The file can be downloaded |
| `ExportFailed` | The export stopped. See `$download->failure`. |

The first five have the `$upload`, the last three the `$download`.

### For every import

```php
namespace App\Listeners;

use App\Models\User;
use App\Notifications\ImportFailed;
use Tekkenking\Sheetload\Events\FileFailed;

class TellTheSender
{
    public function handle(FileFailed $event): void
    {
        User::find($event->upload->options['user_id'])->notify(new ImportFailed($event->upload));
    }
}
```

Laravel finds listeners in `app/Listeners` by itself. They can be queued with `ShouldQueue`.

### Show progress

```php
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Tekkenking\Sheetload\Events\BlockSaved;

Event::listen(function (BlockSaved $event) {
    Cache::put('import-'.$event->upload->id, $event->upload->rows_read.' rows loaded');
});
```

### For one import

Two methods of the import do the same without a listener:

```php
public function done(): void
{
    Cache::forget('balances');
}

public function failed(): void
{
    User::find($this->upload->options['user_id'])->notify(new ImportFailed($this->upload));
}
```

A listener or a method that fails goes to your log. It never stops the file or loads a row twice. For totals, trust the
counts on the upload: if the server dies at the wrong moment, an event can be missed or sent again.

---

## Saving in Your Own Way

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
| Largest tried | 200,000 rows, 86 MB | 1,500,000 rows, 24 MB (reading only) | 65,535 rows, 158 MB |
| Numbers | Numbers | Text | Numbers |
| Codes like `00123` | Kept, if the cell is text | Kept | Kept, if the cell is text |
| Formula never worked out | Makes the row bad, also when the program saved `0` for it, as XlsxWriter does | | Read as `0`: the format cannot say it has no result |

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
| `strictNumbers()` | `false` | [Refuse amounts like `1,500`](#amounts-like-1500) |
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
| `done()`, `failed()` | | [Do something when it ends](#for-one-import) |

---

## Configuration

```bash
php artisan vendor:publish --tag=sheetload-config
```

| Setting | Default | |
| --- | --- | --- |
| `disk`, `folder` | `local`, `sheetload` | Where files are kept. Use a private disk. |
| `delete_when_done` | `false` | Delete a file once it is loaded |
| `block` | `1000` | Rows saved, or read for an export, together |
| `memory` | `512M` | PHP memory for one run |
| `attempts` | `3` | Runs that may die on a file before it is marked failed |
| `keep_failed` | `null` | Days the file of a failed upload is kept. `null`: for ever |
| `keep_exports` | `7` | Days the file of an export is kept. `null`: for ever |
| `keep_problems` | `30` | Days a list of bad rows is kept. `null`: for ever |
| `problems_listed` | `50000` | Problems on one list |
| `currencies` | `Number::CURRENCIES` | Codes taken for money [beside an amount](#amounts-like-1500) |
| `schedule` | `true` | `false` to schedule the three commands yourself |
| `connection` | `null` | Connection of the uploads table. Your models must use the same one. |

| Command | Scheduled | |
| --- | --- | --- |
| `sheetload:run` | Every minute | Loads the files that wait, one after another |
| `sheetload:export` | Every minute | Writes the exports that wait, one after another |
| `sheetload:clean` | Daily | Deletes old exports and lists of bad rows, and old failed files if `keep_failed` is set |

After changing settings on a server, run `php artisan optimize`.

---

## Troubleshooting

| You see | Do |
| --- | --- |
| It stays `waiting` | Check the cron line, or run `php artisan sheetload:run` (or `sheetload:export`) |
| `needs a unique index on (reference)` | Add `$table->unique('reference')` in a migration |
| `Column F holds a value but has no heading` | Give the column a heading. In a `.csv`, look for an amount like `1,500` without quotation marks. |
| `holds a formula without a saved result` | The file was made by a program, not by Excel. Open it in Excel, save it and send it again. |
| `The file has no rows to load` | Nothing stands under the headings. Is it the right file, and is `headingRow()` right? |
| `Loading was cut short 3 times` | Look for a server that restarts or runs out of memory, then `$upload->retry()` |
| A large file is refused on upload | Raise `upload_max_filesize` and `post_max_size` in PHP, and your web server's limit |
| Excel does not add up an exported amount | Name its column in [`numbers()`](#numbers) |
| A date is a number like `46000` | Read it with `ExcelDate::parse()` |
| `This workbook counts its dates from 1904` | [Change its dates](#dates-from-1904) |
| `an "id" that is not its own` | [Select the columns of the join by name](#the-query) |
| Codes in a `.csv` lost their zeros | It was opened and saved in Excel. Export it again and send it as it is. |

## Tests

```bash
composer install && vendor/bin/phpunit
```

They run on SQLite. [tests/TestCase.php](tests/TestCase.php) explains MySQL, MariaDB and PostgreSQL.

## License

MIT. See [LICENSE](LICENSE).
