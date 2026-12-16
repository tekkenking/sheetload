<?php

namespace Tekkenking\Sheetload\Tests;

use Error;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tekkenking\Sheetload\AlreadyUploaded;
use Tekkenking\Sheetload\ExcelDate;
use Tekkenking\Sheetload\OnBadRow;
use Tekkenking\Sheetload\OnDuplicate;
use Tekkenking\Sheetload\RowFailed;
use Tekkenking\Sheetload\Sheetload;
use Tekkenking\Sheetload\SheetloadException;
use Tekkenking\Sheetload\SheetUpload;

/** Gaps found by an outside audit: values lost or misread without a word. */
class AuditTest extends TestCase
{
    private const NO_RESULT = 'holds a formula without a saved result. Open the file in Excel, save it and send it again.';

    /** @return list<list<string>> the list of problems, without its headings */
    private function problems(int $id = 1): array
    {
        return array_map(fn (string $line) => str_getcsv($line, escape: ''), array_slice(explode("\n", trim(Storage::disk('local')->get($this->upload($id)->problems))), 1));
    }

    /** @param list<array> $rows */
    private function load(array $rows, array $headings = self::HEADINGS, string $import = ImportCustomers::class): SheetUpload
    {
        $upload = Sheetload::queue($this->workbook(['S' => [$headings, ...$rows]]), $import, again: true);
        $this->run1();

        return $upload->refresh();
    }

    // 1. formulas without a saved result

    /** @return array<string, array{string}> */
    public static function formulasWithoutResult(): array
    {
        return ['no result' => ['><f>1+2</f>'], 'an empty result, as openpyxl writes it' => ['><f>1+2</f><v></v>'], 'an empty result, closed at once' => ['><f>1+2</f><v/>'],
            'a shared formula' => ['><f t="shared" si="0"/>'], 'said to be a text' => [' t="str"><f>1+2</f>']];
    }

    #[DataProvider('formulasWithoutResult')]
    public function test_a_formula_without_a_saved_result_makes_its_row_bad(string $xml): void
    {
        Exceptions::fake();
        config(['sheetload.block' => 1]);
        $rows = [['A', 'One', 1], ['B', 'Two', new Formula($xml)], ['C', 'Three', 3]];

        $stop = $this->load($rows);
        $this->assertSame(['failed', 3, 'Sheet "S": Cell C3 '.self::NO_RESULT], [$stop->status, $stop->failed_row, $stop->failure]);
        $this->assertSame(['A'], $this->codes());

        DB::table('customers')->delete();
        ImportCustomers::$onBad = OnBadRow::Refuse;
        $refuse = $this->load($rows);
        $this->assertSame(['failed', 3, 1, []], [$refuse->status, $refuse->rows_checked, $refuse->rows_bad, $this->codes()]);
        $this->assertSame([['S', '3', 'C', '', 'Cell C3 '.self::NO_RESULT]], $this->problems($refuse->id));

        ImportCustomers::$onBad = OnBadRow::Skip;
        $this->assertSame(['done', ['A', 'C']], [$this->load($rows)->status, $this->codes()]);
        Exceptions::assertNothingReported();
    }

    public function test_formulas_with_a_result_load_also_when_it_is_empty_text(): void
    {
        $upload = $this->load([['A', 'One', new Formula('><f>1+2</f><v>3</v>')], ['B', new Formula(' t="str"><f>"T"</f><v>Two</v>'), null, new Formula(' t="str"><f>""</f><v></v>')], ['C', 'x', new Formula('><f>1-1</f><v>0</v>')]]);
        $this->assertSame([null, 'done'], [$upload->failure, $upload->status]);
        $this->assertSame(['One', 'Two', 'x'], DB::table('customers')->orderBy('code')->pluck('name')->all());
        $this->assertEquals([3, null, 0], DB::table('customers')->orderBy('code')->pluck('balance')->all());
    }

    public function test_a_formula_without_a_result_outside_the_table_or_in_its_headings(): void
    {
        $formula = new Formula('><f>1+2</f>');
        $this->assertStringContainsString('Cell F2 '.self::NO_RESULT, $this->load([['A', 'One', null, null, null, $formula]])->failure);
        $this->assertSame('Sheet "S": Cell C1 '.self::NO_RESULT, $this->load([['A', 'One', 5]], ['Customer Code', 'Name', $formula, 'Joined'])->failure);

        ImportCustomers::$ignores = true;
        $this->assertNull($this->load([['A', 'One', null, null, null, $formula]])->failure);
    }

    public function test_an_old_excel_file_always_holds_a_result(): void
    {
        if (! class_exists(Xls::class)) {
            $this->markTestSkipped('phpoffice/phpspreadsheet is not installed.');
        }
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([self::HEADINGS, ['A', 'One', '=1+2'], ['B', '="T"&"wo"', null, '=IF(1=1,"","x")']]);
        (new Xls($book))->save($path = $this->text('', 'old.xls'));
        Sheetload::queue($path, ImportCustomers::class);
        $this->run1();
        $this->assertSame([null, ['One', 'Two']], [$this->upload()->failure, DB::table('customers')->orderBy('code')->pluck('name')->all()]);
        $this->assertEquals([3, null], DB::table('customers')->orderBy('code')->pluck('balance')->all());
    }

    // 2. repeated headings

    #[DataProvider('modes')]
    public function test_two_columns_with_values_under_one_heading_refuse_the_sheet(OnBadRow $mode): void
    {
        Exceptions::fake();
        ImportCustomers::$onBad = $mode;
        $headings = ['Customer Code', 'Name', 'Balance', 'Joined', 'BALANCE '];
        $says = 'Sheet "S": Columns C and E have the same heading, "Balance". Give one of them another name, or clear the column that is not needed.';

        $this->assertSame(['failed', 2, $says], array_values($this->load([['A', 'One', 5, null, 7]], $headings)->only('status', 'failed_row', 'failure')));
        $this->assertSame($says, $this->load([['A', 'One', null, null, 7]], $headings)->failure, 'the first is empty, so the value would never be read');
        $this->assertSame([], $this->codes());
        $this->assertNull($this->load([['A', 'One', 5, null, null], ['B', 'Two', 6, null, '  ']], $headings)->failure);
        $this->assertEquals([5, 6], DB::table('customers')->orderBy('code')->pluck('balance')->all());
        Exceptions::assertNothingReported();

        Sheetload::queue($this->text("customer code,name,balance,joined,balance\nC,Three,5,,7\n"), ImportCustomers::class);
        $this->run1();
        $this->assertSame('Columns C and E have the same heading, "balance". Give one of them another name, or clear the column that is not needed.', SheetUpload::latest('id')->first()->failure);
    }

    /** @return array<string, array{OnBadRow}> */
    public static function modes(): array
    {
        return ['stop' => [OnBadRow::Stop], 'refuse' => [OnBadRow::Refuse], 'skip' => [OnBadRow::Skip]];
    }

    public function test_an_import_can_allow_repeated_headings_and_gets_them_as_before(): void
    {
        ImportCustomers::$repeatedHeadings = true;
        ImportCustomers::$onRow = function (array $row) use (&$seen) {
            $seen = array_diff_key($row, ['customer_code' => 0, 'name' => 0, 'joined' => 0]);
        };
        $this->assertNull($this->load([['A', 'One', 5, null, 7, 8]], ['Customer Code', 'Name', 'Balance', 'Joined', 'Balance', 'Balance 2'])->failure);
        $this->assertSame(['balance' => 5, 'balance_2' => 7, 'balance_2_2' => 8], $seen);
    }

    public function test_an_empty_repeated_column_does_not_take_the_name_of_another(): void
    {
        ImportCustomers::$onRow = function (array $row) use (&$seen) {
            $seen = $row;
        };
        $this->assertNull($this->load([['A', 'One', 5, null, null, 8]], ['Customer Code', 'Name', 'Balance', 'Joined', 'Balance', 'Balance 2'])->failure);
        $this->assertSame([5, 8], [$seen['balance'], $seen['balance_2']]);
    }

    // 3. one record twice in a file, with different values

    public function test_rows_that_disagree_about_a_record_are_bad_when_the_import_says_so(): void
    {
        config(['sheetload.block' => 2]);
        $one = [['A', 'One', 5], ['B', 'Bee', 1], ['A', 'One', 5], ['C', null, 1], ['D', 'Dee', 1]];
        $two = [['B', 'Bee', 2], ['C', 'Sea', 1], ['E', 'x', 1], ['E', 'x', 1], ['E', 'x', 3]];
        $queue = fn () => Sheetload::queue($this->workbook(['One' => [self::HEADINGS, ...$one], 'Two' => [self::HEADINGS, ...$two]]), ImportCustomers::class, again: true);

        ImportCustomers::$onBad = OnBadRow::Skip;
        $queue();
        $this->run1();
        $this->assertSame([1, 5, 4], [$this->upload()->rows_bad, $this->upload()->rows_added, $this->upload()->rows_repeated], 'as before, unless asked');

        DB::table('customers')->delete();
        ImportCustomers::$conflicts = true;
        $queue();
        $this->run1();
        $upload = $this->upload(2);
        $this->assertSame(['done', 10, 6, 3, 1], [$upload->status, $upload->rows_checked, $upload->rows_bad, $upload->rows_added, $upload->rows_repeated]);
        $this->assertSame(['A', 'C', 'D'], $this->codes(), 'A is twice the same: repeated, not bad. The other C has no name and is bad by itself.');
        $this->assertSame([
            ['One', '5', 'name', '', 'The name field is required.'],
            ['One', '3', 'code', '', 'Row 2 of the sheet "Two" has the same code but other values.'],
            ['Two', '2', 'code', '', 'Row 3 of the sheet "One" has the same code but other values.'],
            ['Two', '4', 'code', '', 'Row 6 has the same code but other values.'],
            ['Two', '5', 'code', '', 'Row 6 has the same code but other values.'],
            ['Two', '6', 'code', '', 'Row 4 has the same code but other values.'],
        ], $this->problems(2));

        DB::table('customers')->delete();
        ImportCustomers::$onBad = OnBadRow::Refuse;
        $queue();
        $this->run1();
        $this->assertSame(['failed', 6, 3, []], [$this->upload(3)->status, $this->upload(3)->rows_bad, $this->upload(3)->failed_row, $this->codes()]);
        $this->assertStringContainsString('The first is in row 3 of the sheet "One": Row 2 of the sheet "Two" has the same code', $this->upload(3)->failure);
    }

    public function test_more_rows_that_disagree_than_a_list_holds(): void
    {
        config(['sheetload.problems_listed' => 3]);
        ImportCustomers::$conflicts = true;
        ImportCustomers::$onBad = OnBadRow::Skip;
        $upload = $this->load([['Z', 'good'], ...array_map(fn (int $n) => ['K'.intdiv($n, 2), 'Name '.$n], range(0, 19))]);
        $this->assertSame(['failed', 20, 3, []], [$upload->status, $upload->rows_bad, $upload->failed_row, $this->codes()]);
        $this->assertStringContainsString('too many to list', $upload->failure);
        $this->assertSame(['3', '4', '5', ''], array_column($this->problems(), 1));
    }

    public function test_an_import_that_cannot_compare_rows_is_told(): void
    {
        Exceptions::fake();
        ImportCustomers::$conflicts = true;
        $this->assertStringContainsString('OnBadRow::Refuse or OnBadRow::Skip', $this->load([['A', 'x']])->failure);
        ImportCustomers::$onBad = OnBadRow::Refuse;
        ImportCustomers::$unique = [];
        $this->assertStringContainsString('uniqueBy()', $this->load([['A', 'x']])->failure);
        Exceptions::assertReportedCount(2);
    }

    // 4. database errors

    /** @return array<string, array{OnBadRow, string}> */
    public static function faultyQueries(): array
    {
        $cases = [];
        foreach (self::modes() as $name => [$mode]) {
            foreach (['map', 'rules', 'key', 'checkRows', 'wrapped'] as $where) {
                $cases["$where, $name"] = [$mode, $where];
            }
        }

        return $cases;
    }

    #[DataProvider('faultyQueries')]
    public function test_a_database_error_never_shows_its_statement(OnBadRow $mode, string $where): void
    {
        Exceptions::fake();
        ImportCustomers::$onBad = $mode;
        $query = fn () => DB::table('no_such_table')->where('name', 'Secret Person')->get();
        match ($where) {
            'map' => ImportCustomers::$onRow = $query,
            'rules' => ImportCustomers::$rules = ['name' => fn () => $query()],
            'key' => Customer::$onCode = $query,
            'checkRows' => ImportCustomers::$check = $query,
            'wrapped' => ImportCustomers::$onRow = function () use ($query) {
                try {
                    $query();
                } catch (\Throwable $e) {
                    throw new SheetloadException('Not found: '.$e->getMessage(), 0, $e);
                }
            },
        };
        $upload = $this->load([['A', 'One']]);

        $this->assertSame('failed', $upload->status);
        $shown = $upload->failure.($upload->problems ? Storage::disk('local')->get($upload->problems) : '');
        $this->assertStringContainsString('no_such_table', $shown);
        $this->assertStringNotContainsString('Secret Person', $shown);
        $this->assertStringNotContainsString('select *', $shown);
        $logged = Exceptions::reported();
        $this->assertCount(1, $logged);
        for ($e = $logged[0], $all = ''; $e; $e = $e->getPrevious()) {
            $all .= $e->getMessage();
        }
        $this->assertStringContainsString('Secret Person', $all, 'the log has all of it');
    }

    public function test_a_row_the_database_refuses_is_not_shown(): void
    {
        ImportCustomers::$rules = [];
        $upload = $this->load([['SECRET', null, 5]]);
        $this->assertStringContainsString('The database gave an error: ', $upload->failure);
        $this->assertStringContainsString('name', $upload->failure);
        $this->assertStringNotContainsString('SECRET', $upload->failure);
    }

    public function test_an_imports_own_words_about_a_database_error_are_kept(): void
    {
        ImportCustomers::$onRow = function () {
            try {
                DB::table('no_such_table')->get();
            } catch (\Throwable $e) {
                throw new SheetloadException('The members cannot be looked up now.', 0, $e);
            }
        };
        $this->assertSame('Sheet "S": The members cannot be looked up now.', $this->load([['A', 'One']])->failure);
    }

    // 5. trying again after part of the file was saved

    /** Loads until the given code is reached, then stops as a fault would, with the blocks before it saved. */
    private function loadUntil(string $code, array $sheets): SheetUpload
    {
        config(['sheetload.block' => 2]);
        $seen = 0;
        ImportCustomers::$onRow = function (array $row) use ($code, &$seen) {
            if ($row['customer_code'] === $code && ++$seen === 2) {      // the first time is the check
                throw new RuntimeException('a fault');
            }
        };
        $upload = Sheetload::queue($this->workbook(array_map(fn (array $rows) => [self::HEADINGS, ...$rows], $sheets)), ImportCustomers::class);
        $this->run1();
        ImportCustomers::$onRow = null;

        return $upload->refresh();
    }

    /** The rule of an import that does not want a record twice. */
    private function refuseRecorded(): void
    {
        ImportCustomers::$check = function (array $rows) {
            $there = DB::table('customers')->whereIn('code', array_column($rows, 'code'))->pluck('code')->all();

            return array_map(fn () => 'Already recorded.', array_filter($rows, fn (array $row) => in_array($row['code'], $there, true)));
        };
    }

    #[DataProvider('recorded')]
    public function test_rows_the_upload_saved_itself_are_not_bad_when_it_is_tried_again(string $rule): void
    {
        ImportCustomers::$onBad = OnBadRow::Refuse;
        $rule === 'checkRows' ? $this->refuseRecorded() : ImportCustomers::$rules = ['name' => 'required', 'code' => 'unique:customers,code'];
        $upload = $this->loadUntil('C00007', ['One' => $this->customers(1, 5), 'Two' => $this->customers(6, 10)]);
        $this->assertSame(['failed', 5, 5], [$upload->status, $upload->rows_read, DB::table('customers')->count()]);

        $upload->retry();
        $this->run1();
        $upload->refresh();
        $this->assertSame([null, 'done', 10, 0, 10, 10], [$upload->failure, $upload->status, $upload->rows_checked, $upload->rows_bad, $upload->rows_read, $upload->rows_added]);
        $this->assertSame(array_column($this->customers(1, 10), 0), $this->codes());
    }

    /** @return array<string, array{string}> */
    public static function recorded(): array
    {
        return ['checkRows()' => ['checkRows'], 'the rule "unique"' => ['unique']];
    }

    public function test_a_new_problem_after_the_saved_rows_is_still_found(): void
    {
        ImportCustomers::$onBad = OnBadRow::Refuse;
        $this->refuseRecorded();
        $upload = $this->loadUntil('C00004', ['One' => $this->customers(1, 6)]);
        DB::table('customers')->insert(['code' => 'C00006', 'name' => 'from elsewhere']);

        $upload->retry();
        $this->run1();
        $upload->refresh();
        $this->assertSame([['One', '7', '', '', 'Already recorded.']], $this->problems());
        $this->assertSame(['failed', 6, 1, 2], [$upload->status, $upload->rows_checked, $upload->rows_bad, $upload->rows_read]);
        $this->assertStringContainsString('Nothing more was loaded. The first is in row 7', $upload->failure);
    }

    public function test_rows_left_out_before_stay_on_the_list_when_the_file_is_tried_again(): void
    {
        ImportCustomers::$onBad = OnBadRow::Skip;
        $this->refuseRecorded();
        $sheets = ['One' => [['A', 'x'], ['B', null], ['C', 'x']], 'Two' => [['D', 'x'], ['E', null], ['F', 'x'], ['G', 'x'], ['H', null]]];
        $upload = $this->loadUntil('G', $sheets);
        $this->assertSame([3, 5, ['A', 'C', 'D']], [$upload->rows_bad, $upload->rows_read, $this->codes()]);

        // meanwhile a nameless customer is fine: B and E were left out all the same, and must not drop off the list
        ImportCustomers::$rules = [];
        ImportCustomers::$check = null;
        ImportCustomers::$onRow = fn (array $row) => $row['customer_code'] === 'H' ? throw new SheetloadException('Closed.') : null;
        foreach ([1, 2] as $time) {
            $upload->retry();
            if ($time === 1) {      // the new check is cut short: the old list must not be lost with it
                $rows = 0;
                $before = ImportCustomers::$onRow;
                ImportCustomers::$onRow = function (array $row) use (&$rows, $before) {
                    ++$rows === 7 ? throw new Error('power cut') : $before($row);
                };
                $this->run1();
                $this->upload()->update(['status' => 'checking', 'failed_row' => null, 'failure' => null]);
                ImportCustomers::$onRow = $before;
            }
            $this->run1();
            $upload->refresh();
            $this->assertSame([null, 'done', 8, 3, 8, 5], [$upload->failure, $upload->status, $upload->rows_checked, $upload->rows_bad, $upload->rows_read, $upload->rows_added]);
            $this->assertSame([['One', '3', 'name', '', 'The name field is required.'], ['Two', '3', 'name', '', 'The name field is required.'], ['Two', '6', '', '', 'Closed.']], $this->problems());
            $upload->update(['status' => 'failed']);
        }
        $this->assertSame(['A', 'C', 'D', 'F', 'G'], $this->codes());
        $this->assertCount(2, Storage::disk('local')->allFiles(), 'the file and one list');
    }

    public function test_without_the_old_list_it_is_not_guessed_which_rows_were_left_out(): void
    {
        ImportCustomers::$onBad = OnBadRow::Skip;
        $upload = $this->loadUntil('D', ['One' => [['A', 'x'], ['B', null], ['C', 'x'], ['D', 'x']]]);
        $upload->deleteProblems();
        foreach ([1, 2] as $ignored) {
            $upload->retry();
            $this->run1();
            $this->assertStringContainsString('which rows were left out', $upload->refresh()->failure);
        }
        $this->assertSame(['A'], $this->codes());
    }

    public function test_an_import_that_remembers_rows_still_meets_those_already_saved(): void
    {
        ImportCustomers::$onBad = OnBadRow::Refuse;
        config(['sheetload.block' => 2]);
        $seen = 0;
        ImportCustomers::$onRow = function (array $row) use (&$seen) {
            if ($row['customer_code'] === 'C' && ++$seen === 2) {
                throw new RuntimeException('a fault');
            }
        };
        $rows = [['A', 'x'], ['B', 'x'], ['C', 'x'], ['D', 'x']];
        $upload = $this->load($rows, import: ImportThatRemembers::class);
        $this->assertSame(2, $upload->rows_read);

        // the file was changed: its last row now repeats one that is saved
        $rows[3][0] = 'A';
        Storage::disk('local')->put($upload->path, file_get_contents($this->workbook(['S' => [self::HEADINGS, ...$rows]])));
        $upload->retry();
        $this->run1();
        $this->assertSame([['S', '5', '', '', 'Twice in this file.']], $this->problems());
        $this->assertSame(1, $upload->refresh()->rows_bad);
    }

    public function test_a_later_row_that_disagrees_with_a_saved_one_is_bad_and_the_saved_one_is_not(): void
    {
        ImportCustomers::$onBad = OnBadRow::Skip;
        $this->refuseRecorded();
        $upload = $this->loadUntil('C', ['One' => [['A', 'x', 1], ['B', 'x', 1], ['C', 'x', 1], ['A', 'x', 2]]]);
        $this->assertSame(['A', 'B'], $this->codes());
        ImportCustomers::$conflicts = true;
        ImportCustomers::$check = null;
        $upload->retry();
        $this->run1();
        $this->assertSame([['One', '5', 'code', '', 'Row 2 has the same code but other values.']], $this->problems());
        $this->assertSame(['done', 1, ['A', 'B', 'C']], [$upload->refresh()->status, $upload->rows_bad, $this->codes()]);
    }

    // 6. files without rows

    #[DataProvider('modes')]
    public function test_a_file_without_rows_is_not_done(OnBadRow $mode): void
    {
        Exceptions::fake();
        ImportCustomers::$onBad = $mode;
        $none = 'The file has no rows to load: there is nothing under its headings.';
        foreach ([$this->workbook(['S' => [self::HEADINGS]]), $this->workbook(['S' => [], 'T' => [self::HEADINGS, [null, '  ']]]), $this->text("customer code,name,balance,joined\n,,,\n")] as $path) {
            $upload = Sheetload::queue($path, ImportCustomers::class, again: true);
            $this->run1();
            $this->assertSame(['failed', $none], [$upload->refresh()->status, $upload->failure]);
        }

        ImportCustomers::$required = ['Name', 'Amount'];
        $this->assertSame('Sheet "S": The column "Amount" is missing.', $this->load([])->failure);

        $upload = Sheetload::queue($this->workbook(['Notes' => [self::HEADINGS, ['A', 'x']], 'More' => []]), ImportOfMarch::class);
        $this->run1();
        $this->assertSame('None of the sheets in this file is one to load: "Notes", "More".', $upload->refresh()->failure);
        Exceptions::assertNothingReported();
    }

    public function test_an_empty_sheet_beside_a_filled_one_and_rows_passed_over_are_fine(): void
    {
        ImportCustomers::$required = ['Name'];
        $upload = Sheetload::queue($this->workbook(['Empty' => [], 'One' => [self::HEADINGS, ['A', 'x']], 'Only headings' => [self::HEADINGS]]), ImportCustomers::class);
        $this->run1();
        $this->assertSame([null, 'done'], [$upload->refresh()->failure, $upload->status]);
        $this->assertSame('done', $this->load([['TOTAL', null, 5]])->status);

        // a file that was cut short after its last row goes on to its end
        $upload->update(['status' => 'loading']);
        $this->run1();
        $this->assertSame('done', $upload->refresh()->status);
    }

    // 7. numbers that are not dates

    public function test_a_number_far_from_our_time_is_not_a_date(): void
    {
        foreach ([2025, 20250331, 0, 0.5, -5, 3653, 73416, 1e300] as $number) {
            try {
                ExcelDate::parse($number);
                $this->fail((string) $number);
            } catch (SheetloadException $e) {
                $this->assertSame('"'.$number.'" is not a date between 1910-01-01 and 2100-12-31.', $e->getMessage());
            }
        }
        $this->assertSame(['1910-01-01', '2100-12-31'], [ExcelDate::parse(3654)->toDateString(), ExcelDate::parse(73415.9)->toDateString()]);

        foreach (['09/12/25', '09/12/0205'] as $text) {      // read by PHP as the years 25 and 205
            try {
                ExcelDate::parse($text, 'd/m/Y');
                $this->fail($text);
            } catch (SheetloadException $e) {
                $this->assertSame('"'.$text.'" is not a date between 1910-01-01 and 2100-12-31.', $e->getMessage());
            }
        }
        $this->assertSame('2025-12-09', ExcelDate::parse('09/12/25', 'd/m/Y', 'd/m/y')->toDateString(), 'the next format may fit');
    }

    public function test_the_range_of_dates_can_be_changed(): void
    {
        $this->assertSame('1905-07-17', ExcelDate::parseBetween('1900-01-01', '2000-12-31', 2025)->toDateString());
        $this->assertSame('1899-12-30 12:00:00', ExcelDate::parseBetween('1899-12-30', '2100-12-31', 0.5)->toDateTimeString());
        $this->assertSame('1850-03-01', ExcelDate::parseBetween('1800-01-01', '1900-12-31', '01/03/1850', 'd/m/Y')->toDateString());
        $this->assertNull(ExcelDate::parseBetween('2025-01-01', '2025-12-31', ''));
        $this->assertSame('2025-12-31 18:00:00', ExcelDate::parseBetween('2025-01-01', '2025-12-31', 46022.75)->toDateTimeString());
        $this->expectExceptionMessage('"01/01/2026" is not a date between 2025-01-01 and 2025-12-31.');
        ExcelDate::parseBetween('2025-01-01', '2025-12-31', '01/01/2026', 'd/m/Y');
    }

    // 8. files of failed uploads

    public function test_files_of_failed_uploads_are_deleted_after_their_days_when_asked(): void
    {
        $failed = Sheetload::queue($this->sheet([['A', null]]), ImportCustomers::class);
        $done = Sheetload::queue($this->sheet([['B', 'x']]), ImportCustomers::class);
        $this->run1();
        $clean = function (int $days, ?int $keep) {
            config(['sheetload.keep_failed' => $keep]);
            $this->travel($days)->days();
            $this->artisan('sheetload:clean')->assertSuccessful();
        };

        $clean(400, null);
        $this->assertTrue($failed->refresh()->fileExists(), 'off by default');
        $this->assertNull((require __DIR__.'/../config/sheetload.php')['keep_failed']);
        $failed->touch();
        $clean(6, 7);
        $this->assertTrue($failed->refresh()->fileExists());
        $clean(2, 7);
        $this->assertSame([false, true], [$failed->refresh()->fileExists(), $done->refresh()->fileExists()]);
    }

    public function test_deleting_the_list_does_not_keep_the_file_longer(): void
    {
        config(['sheetload.keep_problems' => 5, 'sheetload.keep_failed' => 10]);
        ImportCustomers::$onBad = OnBadRow::Refuse;
        $failed = $this->load([['A', null]]);
        foreach ([6 => [null, true], 11 => [null, false]] as $day => $expected) {
            $this->travelTo($failed->updated_at->addDays($day));
            $this->artisan('sheetload:clean')->assertSuccessful();
            $this->assertSame($expected, [$failed->fresh()->problems, $failed->fresh()->fileExists()]);
        }
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_a_failed_file_that_is_gone_must_be_sent_again_and_goes_on_where_it_was(): void
    {
        config(['sheetload.block' => 1]);
        ImportCustomers::$unique = [];      // nothing but the saved place keeps rows from being repeated
        $path = $this->sheet([['A', 'x'], ['B', null], ['C', 'x']]);
        $upload = Sheetload::queue(new UploadedFile($path, 'March.xlsx', null, null, true), ImportCustomers::class, ['user_id' => 5]);
        $this->run1();
        $this->assertSame(['failed', ['A']], [$upload->refresh()->status, $this->codes()]);

        try {
            Sheetload::queue($path, ImportCustomers::class);
            $this->fail('The file is still there: retry() is the way.');
        } catch (AlreadyUploaded) {
        }

        Storage::disk('local')->delete($upload->path);
        try {
            $upload->retry();
            $this->fail('There is nothing to try again.');
        } catch (SheetloadException $e) {
            $this->assertSame('The file is no longer kept on the server. Send it again.', $e->getMessage());
        }
        $this->assertSame('failed', $upload->refresh()->status);

        ImportCustomers::$rules = [];
        ImportCustomers::$onRow = fn (array $row) => $row['name'] === null ? throw new SheetloadException('No name.') : null;
        $again = Sheetload::queue($path, ImportCustomers::class);
        $this->assertSame([$upload->id, 'waiting', 'March.xlsx', ['user_id' => 5]], [$again->id, $again->status, $again->name, $again->options]);
        $this->run1();
        $this->assertSame(['failed', 3, ['A']], [$again->refresh()->status, $again->failed_row, $this->codes()], 'it went on after A');
    }
}
