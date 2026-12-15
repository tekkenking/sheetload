<?php

namespace Tekkenking\Sheetload\Tests;

use Error;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tekkenking\Sheetload\OnBadRow;
use Tekkenking\Sheetload\Sheetload;
use Tekkenking\Sheetload\SheetloadException;

class CheckTest extends TestCase
{
    /** @return list<list<string>> the list of problems, without its headings */
    private function problems(int $id = 1): array
    {
        $text = Storage::disk('local')->get($this->upload($id)->problems);
        $this->assertStringStartsWith("\xEF\xBB\xBFSheet,Row,Column,Value,Problem\n", $text);

        return array_map(fn (string $line) => str_getcsv($line, escape: ''), array_slice(explode("\n", trim($text)), 1));
    }

    /** Ten customers on two sheets; rows 3 and 5 of the second have no name. */
    private function tenWithTwoBad(): string
    {
        $two = $this->customers(6, 10);
        $two[1][1] = $two[3][1] = null;

        return $this->workbook(['One' => [self::HEADINGS, ...$this->customers(1, 5)], 'Two' => [self::HEADINGS, ...$two]]);
    }

    public function test_a_file_with_bad_rows_is_refused_before_anything_is_saved(): void
    {
        Exceptions::fake();
        config(['sheetload.block' => 2]);
        ImportCustomers::$onBad = OnBadRow::Refuse;
        Sheetload::queue($this->tenWithTwoBad(), ImportCustomers::class);
        $this->run1();

        $upload = $this->upload();
        $this->assertSame(['failed', 10, 2, 0, 3], [$upload->status, $upload->rows_checked, $upload->rows_bad, $upload->rows_read, $upload->failed_row]);
        $this->assertSame('2 of 10 rows have problems. Nothing was loaded. The first is in row 3 of the sheet "Two": The name field is required.', $upload->failure);
        $this->assertSame([], $this->codes());
        $this->assertNull($upload->checked_at, 'never marked as passed: a crash at that moment must not let it load');
        $this->assertSame([['Two', '3', 'name', '', 'The name field is required.'], ['Two', '5', 'name', '', 'The name field is required.']], $this->problems());
        Exceptions::assertNothingReported();

        // put right and tried again: checked afresh, and the old list is gone
        $old = $upload->problems;
        Storage::disk('local')->put($upload->path, file_get_contents($this->workbook(['One' => [self::HEADINGS, ...$this->customers(1, 10)]])));
        $upload->retry();
        $this->run1();
        $this->assertSame(['done', 10, 0, 10, null], [$this->upload()->status, $this->upload()->rows_checked, $this->upload()->rows_bad, $this->upload()->rows_added, $this->upload()->problems]);
        Storage::disk('local')->assertMissing($old);
    }

    public function test_good_rows_are_loaded_and_bad_ones_listed(): void
    {
        config(['sheetload.block' => 2]);
        ImportCustomers::$onBad = OnBadRow::Skip;
        Sheetload::queue($this->tenWithTwoBad(), ImportCustomers::class);
        $this->assertStringContainsString('8 added, 0 repeated, 2 bad', $this->run1());

        $upload = $this->upload();
        $this->assertSame(['done', null, 10, 2, 10, 8], [$upload->status, $upload->failure, $upload->rows_checked, $upload->rows_bad, $upload->rows_read, $upload->rows_added]);
        $this->assertSame(['C00001', 'C00002', 'C00003', 'C00004', 'C00005', 'C00006', 'C00008', 'C00010'], $this->codes());
        $this->assertCount(2, $this->problems());
    }

    public function test_a_file_with_more_bad_rows_than_allowed_is_not_loaded(): void
    {
        ImportCustomers::$onBad = OnBadRow::Skip;
        foreach ([19.9, 20, null] as $limit) {
            ImportCustomers::$limit = $limit;
            Sheetload::queue($this->tenWithTwoBad(), ImportCustomers::class, again: true);
            $this->run1();
        }
        $this->assertSame(['failed', 'done', 'done'], [$this->upload(1)->status, $this->upload(2)->status, $this->upload(3)->status]);
        $this->assertStringStartsWith('2 of 10 rows have problems, more than the 19.9% allowed. Nothing was loaded.', $this->upload()->failure);
        $this->assertSame([0, 8], [$this->upload(1)->rows_added, $this->upload(2)->rows_added]);

        Sheetload::queue($this->csv([self::HEADINGS, ['A', null]]), ImportCustomers::class);
        $this->run1();
        $this->assertSame('1 of 1 row has a problem. Nothing was loaded. The first is in row 2: The name field is required.', $this->upload(4)->failure, 'not one good row: not "done"');
    }

    public function test_every_kind_of_problem_is_listed_in_the_order_of_the_sheet(): void
    {
        ImportCustomers::$onBad = OnBadRow::Refuse;
        ImportCustomers::$check = fn (array $rows) => array_map(
            fn (array $row) => $row['code'] === 'TWICE' ? ['code' => 'This customer left.', 'balance' => 'Must be 0.'] : 'Unknown customer.',
            array_filter($rows, fn (array $row) => in_array($row['code'], ['TWICE', 'WHO'], true)),
        );
        Sheetload::queue($this->workbook(['=S' => [
            self::HEADINGS,
            ['TWICE', 'x', 5],
            ['A', '=cmd', null, 'soon'],            // map() cannot read the date
            [null, 'x'],                            // no code, which tells one record from another
            ['B', 'x', null, null, -777],           // no heading
            ['GOOD', 'x'],
            ['WHO', 'x'],
            ['C', null],
        ]]), ImportCustomers::class);
        $this->run1();

        $this->assertSame([
            ["'=S", '2', 'code', 'TWICE', 'This customer left.'],
            ["'=S", '2', 'balance', '5', 'Must be 0.'],
            ["'=S", '3', '', '', '"soon" is not a date (d/m/Y).'],
            ["'=S", '4', '', '', '"code" is empty, and it is what tells one record from another.'],
            ["'=S", '5', 'E', '-777', 'Column E holds a value but has no heading.'],
            ["'=S", '7', '', '', 'Unknown customer.'],
            ["'=S", '8', 'name', '', 'The name field is required.'],
        ], $this->problems());
        $this->assertSame([7, 6], [$this->upload()->rows_checked, $this->upload()->rows_bad]);

        // the same rows are left out, also where the list spells the sheet's name otherwise
        ImportCustomers::$onBad = OnBadRow::Skip;
        $this->upload()->retry();
        $this->run1();
        $this->assertSame(['done', ['GOOD']], [$this->upload()->status, $this->codes()]);
    }

    public function test_an_import_may_fill_in_the_key_in_its_own_save(): void
    {
        ImportCustomers::$onBad = OnBadRow::Refuse;
        Sheetload::queue($this->sheet([['A', 'x'], [null, 'x']]), ImportWithOwnSave::class);
        $this->run1();
        $this->assertSame([null, ['A', 'made up']], [$this->upload()->failure, $this->codes()]);
    }

    public function test_what_an_import_remembers_of_the_check_does_not_meet_the_load(): void
    {
        ImportCustomers::$onBad = OnBadRow::Skip;
        Sheetload::queue($this->sheet([['A', 'x'], ['B', 'x'], ['A', 'x']]), ImportThatRemembers::class);
        $this->run1();
        $this->assertSame(['done', 1, ['A', 'B']], [$this->upload()->status, $this->upload()->rows_bad, $this->codes()]);
    }

    public function test_what_could_run_as_a_formula_is_listed_as_text(): void
    {
        ImportCustomers::$onBad = OnBadRow::Refuse;
        ImportCustomers::$check = fn (array $rows) => array_map(fn () => ['name' => 'No.'], $rows);
        Sheetload::queue($this->sheet([['A', '=HYPERLINK("x")'], ['B', '-5'], ['C', "@SUM(1)\n2"], ['D', '00123']]), ImportCustomers::class);
        $this->run1();
        $text = Storage::disk('local')->get($this->upload()->problems);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"x\"\")\"", $text);
        $this->assertStringContainsString(',-5,', $text);
        $this->assertStringContainsString("\"'@SUM(1)\n2\"", $text);
        $this->assertStringContainsString(',00123,', $text);
    }

    public function test_a_fault_that_is_not_the_rows_stops_the_file_and_leaves_no_row_out(): void
    {
        Exceptions::fake();
        ImportCustomers::$onBad = OnBadRow::Skip;
        ImportCustomers::$onRow = fn (array $row) => $row['customer_code'] === 'C00002' ? throw new RuntimeException('connection lost') : null;
        Sheetload::queue($this->sheet($this->customers(1, 3)), ImportCustomers::class);
        $this->run1();
        $this->assertSame(['failed', 3, 0], [$this->upload()->status, $this->upload()->failed_row, $this->upload()->rows_bad]);
        $this->assertSame([], $this->codes());
        Exceptions::assertReportedCount(1);
    }

    public function test_a_row_that_goes_bad_after_the_check_stops_the_file_instead_of_vanishing(): void
    {
        ImportCustomers::$onBad = OnBadRow::Skip;
        $times = 0;
        ImportCustomers::$onRow = function (array $row) use (&$times) {
            if ($row['customer_code'] === 'C00002' && ++$times === 2) {
                throw new SheetloadException('This customer left just now.');
            }
        };
        Sheetload::queue($this->sheet([...$this->customers(1, 3), ['X', null]]), ImportCustomers::class);
        $this->run1();
        $this->assertSame(['failed', 3, 'Sheet "Sheet1": This customer left just now.'], [$this->upload()->status, $this->upload()->failed_row, $this->upload()->failure]);

        // and without its list, a file that goes on does not guess which rows to leave out
        ImportCustomers::$onRow = null;
        Storage::disk('local')->delete($this->upload()->problems);
        $this->upload()->update(['status' => 'loading']);
        $this->run1();
        $this->assertStringContainsString('list of problems is no longer there', $this->upload()->failure);
        $this->upload()->retry();
        $this->run1();
        $this->assertSame(['done', ['C00001', 'C00002', 'C00003']], [$this->upload()->status, $this->codes()]);
    }

    public function test_a_check_cut_short_starts_again_and_a_load_cut_short_is_not_checked_twice(): void
    {
        config(['sheetload.block' => 2]);
        ImportCustomers::$onBad = OnBadRow::Skip;
        ImportCustomers::$unique = [];      // nothing but the saved place keeps rows from being repeated
        Sheetload::queue($this->tenWithTwoBad(), ImportCustomers::class);
        $cutAt = function (int $row) {
            $rows = 0;
            ImportCustomers::$onRow = function () use (&$rows, $row) {
                if (++$rows === $row) {
                    throw new Error('power cut');
                }
            };
        };

        $cutAt(9);
        $this->run1();
        $this->assertSame([7, 0, null], [$this->upload()->rows_checked, $this->upload()->rows_read, $this->upload()->checked_at]);
        $this->upload()->update(['status' => 'checking', 'failed_row' => null, 'failure' => null]);      // as a crash leaves it

        $cutAt(10 + 7);      // the check goes through, then the load is cut in the second sheet: C00008, row 4 of it
        $this->run1();
        $this->assertSame([10, 2, 7], [$this->upload()->rows_checked, $this->upload()->rows_bad, $this->upload()->rows_read]);
        $this->upload()->update(['status' => 'loading', 'failed_row' => null, 'failure' => null]);

        ImportCustomers::$onRow = null;
        ImportCustomers::$seen = [];
        $this->run1();
        $this->assertSame(['done', 10, 8], [$this->upload()->status, $this->upload()->rows_read, $this->upload()->rows_added]);
        $this->assertSame(['C00001', 'C00002', 'C00003', 'C00004', 'C00005', 'C00006', 'C00008', 'C00010'], $this->codes());
        $this->assertCount(2, preg_grep('/^map/', ImportCustomers::$seen), 'only the rows that were left');
    }

    public function test_a_second_run_that_slips_past_the_lock_does_not_mix_its_check_with_the_first(): void
    {
        config(['sheetload.block' => 2]);
        ImportCustomers::$onBad = OnBadRow::Refuse;
        Sheetload::queue($this->sheet($this->customers(1, 6)), ImportCustomers::class);
        ImportCustomers::$onRow = fn (array $row) => $row['customer_code'] === 'C00004' ? DB::table('sheet_uploads')->update(['rows_checked' => 0, 'attempts' => 2]) : null;
        $this->run1();
        $this->assertSame(['checking', 0, []], [$this->upload()->status, $this->upload()->rows_checked, $this->codes()]);
    }

    #[DataProvider('modes')]
    public function test_a_missing_column_refuses_the_file(OnBadRow $mode): void
    {
        Exceptions::fake();
        ImportCustomers::$onBad = $mode;
        ImportCustomers::$required = ['Customer Code', 'name', 'Amount Paid'];
        Sheetload::queue($this->sheet($this->customers(1, 2)), ImportCustomers::class);
        Sheetload::queue($this->csv([['customer code'], ['A']]), ImportCustomers::class);
        Sheetload::queue($this->workbook(['One' => [['Customer Code', 'Name', 'Balance', 'Joined', 'AMOUNT  PAID'], ['A', 'x']], 'Empty' => []]), ImportCustomers::class);
        $this->run1();
        $this->assertSame(['Sheet "Sheet1": The column "Amount Paid" is missing.', 'These columns are missing: "name", "Amount Paid".', null], [$this->upload()->failure, $this->upload(2)->failure, $this->upload(3)->failure]);
        $this->assertSame(['A'], $this->codes());
        Exceptions::assertNothingReported();
    }

    /** @return array<string, array{OnBadRow}> */
    public static function modes(): array
    {
        return ['stop' => [OnBadRow::Stop], 'refuse' => [OnBadRow::Refuse], 'skip' => [OnBadRow::Skip]];
    }

    public function test_rows_are_checked_a_block_at_a_time_also_when_the_first_bad_one_stops_the_file(): void
    {
        config(['sheetload.block' => 2]);
        $asked = [];
        ImportCustomers::$check = function (array $rows) use (&$asked) {
            $asked[] = array_keys($rows);

            return isset($rows[5]) ? [5 => 'Unknown customer.'] : [];
        };
        Sheetload::queue($this->sheet($this->customers(1, 6)), ImportCustomers::class);
        $this->run1();
        $this->assertSame([[2, 3], [4, 5]], $asked);
        $this->assertSame(['failed', 5, 'Sheet "Sheet1": Unknown customer.', ['C00001', 'C00002']], [$this->upload()->status, $this->upload()->failed_row, $this->upload()->failure, $this->codes()]);

        ImportCustomers::$check = fn () => ['Unknown customer.'];      // a list, where row numbers belong
        Sheetload::queue($this->sheet($this->customers(8, 9)), ImportCustomers::class);
        $this->run1();
        $this->assertStringContainsString('Its keys must be row numbers', $this->upload(2)->failure);
    }

    public function test_a_list_that_is_full_says_so_and_no_row_is_left_out_unlisted(): void
    {
        config(['sheetload.problems_listed' => 2]);
        ImportCustomers::$onBad = OnBadRow::Skip;
        Sheetload::queue($this->sheet([['A', null], ['B', null], ['C', null], ['D', null], ['E', 'x']]), ImportCustomers::class);
        $this->run1();
        $this->assertStringStartsWith('4 of 5 rows have problems, too many to list. Nothing was loaded.', $this->upload()->failure);
        $this->assertSame(['2', '3', ''], array_column($this->problems(), 1));
        $this->assertStringContainsString('Only the first 2 are listed', $this->problems()[2][4]);

        config(['sheetload.problems_listed' => 4]);
        $this->upload()->retry();
        $this->run1();
        $this->assertSame(['done', ['E']], [$this->upload()->status, $this->codes()]);
    }

    public function test_the_list_can_be_downloaded_and_is_deleted_after_its_days(): void
    {
        ImportCustomers::$onBad = OnBadRow::Skip;
        Sheetload::queue($this->sheet([['A', 'x'], ['B', null]], 'March 5% ₦.xlsx'), ImportCustomers::class);
        Sheetload::queue($this->sheet([['C', 'x']]), ImportCustomers::class);
        $this->run1();

        $response = $this->upload()->downloadProblems();
        $this->assertStringContainsString("filename*=utf-8''March%205%25%20%E2%82%A6%20-%20problems.csv", $response->headers->get('content-disposition'));
        ob_start();
        $response->sendContent();
        $this->assertStringContainsString('The name field is required.', ob_get_clean());
        $this->assertNull($this->upload(2)->downloadProblems());

        $path = $this->upload()->problems;
        $this->travel(29)->days();
        $this->artisan('sheetload:clean')->assertSuccessful();
        Storage::disk('local')->assertExists($path);
        $this->travel(2)->days();
        config(['sheetload.keep_problems' => null]);
        $this->artisan('sheetload:clean')->assertSuccessful();
        Storage::disk('local')->assertExists($path);
        config(['sheetload.keep_problems' => 30]);
        $this->artisan('sheetload:clean')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
        $this->assertSame([null, 1], [$this->upload()->problems, $this->upload()->rows_bad]);
        $this->assertNull($this->upload()->downloadProblems());
    }

    public function test_a_damaged_file_is_found_out_by_the_check(): void
    {
        config(['sheetload.block' => 1]);
        ImportCustomers::$onBad = OnBadRow::Skip;
        Sheetload::queue($this->text("customer code,name,balance,joined\nA,One,,\nB,\"Two,,\nC,x,,\n"), ImportCustomers::class);
        $this->run1();
        $this->assertSame(['failed', 3, []], [$this->upload()->status, $this->upload()->failed_row, $this->codes()]);
        $this->assertStringContainsString('never closed', $this->upload()->failure);
    }

    public function test_old_excel_files_are_checked_too(): void
    {
        if (! class_exists(Xls::class)) {
            $this->markTestSkipped('phpoffice/phpspreadsheet is not installed.');
        }

        // more rows than the reader takes at a time (5,000), with bad ones on both sides of that line and on the second sheet
        $one = $this->customers(1, 5100);
        $one[4998][1] = $one[4999][1] = null;      // rows 5000 and 5001
        $book = new Spreadsheet();
        $book->getActiveSheet()->setTitle('One')->fromArray([self::HEADINGS, ...$one]);
        $book->createSheet()->setTitle('Two')->fromArray([self::HEADINGS, ['X1', 'x'], ['X2', 'x', null, 'soon'], ['X3', 'x', null, null, 777]]);
        (new Xls($book))->save($path = $this->text('', 'old.xls'));

        ImportCustomers::$onBad = OnBadRow::Refuse;
        $this->assertStringEndsWith('.xls', Sheetload::queue($path, ImportCustomers::class)->path);
        $this->run1();
        $this->assertSame(['failed', 5103, 4, 0, 5000], [$this->upload()->status, $this->upload()->rows_checked, $this->upload()->rows_bad, $this->upload()->rows_read, $this->upload()->failed_row]);
        $this->assertSame([], $this->codes());
        $this->assertSame([
            ['One', '5000', 'name', '', 'The name field is required.'],
            ['One', '5001', 'name', '', 'The name field is required.'],
            ['Two', '3', '', '', '"soon" is not a date (d/m/Y).'],
            ['Two', '4', 'E', '777', 'Column E holds a value but has no heading.'],
        ], $this->problems());

        ImportCustomers::$onBad = OnBadRow::Skip;
        $this->upload()->retry();
        $this->run1();
        $this->assertSame(['done', null, 5099], [$this->upload()->status, $this->upload()->failure, $this->upload()->rows_added]);
        $this->assertSame(5099, DB::table('customers')->count());
        $this->assertSame(0, DB::table('customers')->whereIn('code', ['C04999', 'C05000', 'X2', 'X3'])->count());
    }
}
