# Sheetload and Laravel Excel on one file

## Import

One `.xlsx` file with five columns goes into one table, with the same validation rules and the same unique key. Laravel
Excel is set up as its documentation advises for large files: chunks, batch inserts of 1,000 rows, and upserts. Both
leave the same rows in the table, with the same total.

| Rows | | Memory | Time |
| --- | --- | --- | --- |
| 10,000 | Sheetload | 70 MB | 3 s |
| 10,000 | Laravel Excel, chunks of 1,000 | 179 MB | 8 s |
| 50,000 | Sheetload | 77 to 81 MB | 13 s |
| 50,000 | Laravel Excel, chunks of 10,000 | 642 MB | 28 s |
| 50,000 | Laravel Excel, chunks of 1,000 | 618 MB | 128 s |
| 200,000 | Sheetload | 86 MB | not timed: the computer was busy |

Measured on 16 December 2026 with Sheetload 0.3.0, Laravel Excel 4.0.7, PhpSpreadsheet 5.13.0, Laravel 13.47 and PHP 8.5
on a Mac, with SQLite. Memory is the most the whole process held, Laravel included.

Memory came out the same each time, within 4 MB. Times depend on the computer: in a second run, while it was busy, the
three 50,000-row loads took 38, 71 and 199 seconds. The order was the same.

**Why the difference.** Laravel Excel asks PhpSpreadsheet to open the workbook again for every chunk. Small chunks mean
opening it many times, large chunks mean holding more cells. Sheetload goes through the compressed file once and holds
one row at a time, plus the block it is about to save.

**What it does not show.** Laravel Excel can spread the chunks over several queue workers, which shortens the time but not
the memory each one needs. It also does much that Sheetload does not, such
as styles, totals and other file formats.

## Export

The same five columns from one table to an `.xlsx` file, with dates as real dates. Laravel Excel uses `FromQuery`.

| Rows | | Memory | Time |
| --- | --- | --- | --- |
| 50,000 | Sheetload | 68 MB | 3 s |
| 50,000 | Laravel Excel | 259 MB | 10 s |
| 200,000 | Sheetload | 76 MB | 12 s |
| 200,000 | Laravel Excel | 800 MB | 44 s |

On MySQL, Sheetload wrote 1,100,000 rows in 71 seconds with 84 MB, on two sheets. Microsoft Excel opened the file.

**Why the difference.** Laravel Excel builds the workbook in memory, where it can still be styled, and saves it at the end.
Sheetload writes each row to the disk and forgets it, so it cannot style or change what it has written.

## Do it yourself

In an empty folder, with [benchmark.php](benchmark.php) in it:

```bash
composer init --name=me/benchmark --no-interaction
composer config repositories.sheetload vcs https://github.com/tekkenking/sheetload
composer require tekkenking/sheetload maatwebsite/excel orchestra/testbench

php benchmark.php make 50000
/usr/bin/time -l php benchmark.php sheetload 50000        # on Linux: /usr/bin/time -v
/usr/bin/time -l php benchmark.php excel 50000 10000
/usr/bin/time -l php benchmark.php export-sheetload 200000
/usr/bin/time -l php benchmark.php export-excel 200000
```
