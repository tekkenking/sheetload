<?php

namespace Tekkenking\Sheetload\Tests;

use DateTimeImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PHPUnit\Framework\Attributes\DataProvider;
use Tekkenking\Sheetload\Number;
use Tekkenking\Sheetload\OnBadRow;
use Tekkenking\Sheetload\SheetDownload;
use Tekkenking\Sheetload\Sheetload;
use Tekkenking\Sheetload\SheetUpload;
use ZipArchive;

/** Gaps found by the outside audit of 0.3.0. */
class SecondAuditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ExportCustomers::reset();
        ImportCustomers::$rules = [];
        CustomerWithMoney::$more = [];
        config(['sheetload.block' => 3]);

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('branch_no')->nullable();
            $table->string('reference');
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->string('branch_no')->primary();
            $table->string('town');
        });
    }

    // 1. a join that puts another table's key in the place of the model's

    /** Ten payments whose customers' ids run the other way; the last two have no customer. */
    private function payments(): void
    {
        DB::table('branches')->insert([['branch_no' => 'B1', 'town' => 'Jos'], ['branch_no' => 'B2', 'town' => 'Aba']]);
        DB::table('customers')->insert(array_map(fn (int $n) => ['id' => $n, 'code' => 'C'.$n, 'name' => 'Customer '.$n], range(1, 20)));
        DB::table('payments')->insert(array_map(fn (int $n) => ['id' => $n, 'customer_id' => $n > 8 ? null : 20 - $n, 'branch_no' => 'B'.($n % 2 + 1), 'reference' => 'P'.$n], range(1, 10)));
        ExportCustomers::$headings = ['Id', 'Reference'];
        ExportCustomers::$map = fn (Payment $payment) => [$payment->id, $payment->reference];
    }

    private function export(callable $query): SheetDownload
    {
        ExportCustomers::$query = $query;
        $download = Sheetload::export(ExportCustomers::class, 'Payments.csv');
        Artisan::call('sheetload:export');

        return $download->refresh();
    }

    /** @return list<string> the rows of the file */
    private function lines(SheetDownload $download): array
    {
        return array_slice(explode("\r\n", trim(Storage::disk('local')->get($download->path))), 1);
    }

    /** @return array<string, array{callable}> */
    public static function queriesWithAnotherKey(): array
    {
        $joined = fn () => Payment::query()->join('customers', 'customers.id', '=', 'payments.customer_id');

        return [
            'a join without select()' => [$joined],
            'the other key selected too' => [fn () => $joined()->select('payments.*', 'customers.id')],
            'the other key selected alone' => [fn () => $joined()->select('customers.id', 'payments.reference')],
            'a left join' => [fn () => Payment::query()->leftJoin('customers', 'customers.id', '=', 'payments.customer_id')],
            'a left join that finds nothing' => [fn () => Payment::query()->leftJoin('customers', 'customers.id', '=', 'payments.customer_id')->whereNull('customers.id')],
            'something else under the name' => [fn () => Payment::query()->select('reference')->selectRaw('id + 1 as id')],
        ];
    }

    #[DataProvider('queriesWithAnotherKey')]
    public function test_an_export_whose_records_carry_another_id_is_refused(callable $query): void
    {
        $this->payments();
        $mapped = [];
        ExportCustomers::$map = function (Payment $payment) use (&$mapped) {
            $mapped[] = $payment->id;

            return [$payment->id, $payment->reference];
        };
        $download = $this->export($query);
        $this->assertSame(['failed', null], [$download->status, $download->path]);
        $this->assertSame('The query gives '.Payment::class.' an "id" that is not its own, so another column has taken its place. Select the columns by name, and the other under a name of its own: '
            .'->select(\'payments.*\', \'other.id as other_id\').', $download->failure);
        $this->assertSame([], $mapped, 'map() never met a wrong record');
    }

    /** @return array<string, array{callable, 1?: int}> */
    public static function queriesWithTheirOwnKey(): array
    {
        $joined = fn (string $how = 'join') => Payment::query()->$how('customers', 'customers.id', '=', 'payments.customer_id');

        return [
            'no join' => [fn () => Payment::query(), 10],
            'a relation' => [fn () => Payment::query()->with('customer')->withCount('customer'), 10],
            'a condition on a relation' => [fn () => Payment::query()->whereHas('customer'), 8],
            'a join with select()' => [fn () => $joined()->select('payments.*'), 8],
            'a join with the other key renamed' => [fn () => $joined()->select('payments.*', 'customers.id as customer_key'), 8],
            'a left join with select()' => [fn () => $joined('leftJoin')->select('payments.*', 'customers.name'), 10],
            'a table whose key has another name' => [fn () => Payment::query()->join('branches', 'branches.branch_no', '=', 'payments.branch_no'), 10],
            'columns by name' => [fn () => Payment::query()->select('reference', 'id'), 10],
            'a computed column' => [fn () => Payment::query()->select('payments.*')->selectRaw('? as label', ['x'])->distinct(), 10],
        ];
    }

    #[DataProvider('queriesWithTheirOwnKey')]
    public function test_every_record_is_exported_once(callable $query, int $count): void
    {
        $this->payments();
        $seen = [];
        ExportCustomers::$map = function (Payment $payment) use (&$seen) {
            $seen += $payment->getAttributes();

            return [$payment->id, $payment->reference];
        };
        $download = $this->export($query);
        $this->assertSame([null, 'done', $count, $count], [$download->failure, $download->status, $download->rows_total, $download->rows_written]);
        $this->assertSame(array_map(fn (int $n) => "$n,P$n", range(1, $count)), $this->lines($download));
        $this->assertSame([], preg_grep('/sheetload/', array_keys($seen)), 'what the package adds for itself is not for map()');
    }

    public function test_a_join_that_repeats_a_record_is_still_refused(): void
    {
        $this->payments();
        $download = $this->export(fn () => Payment::query()->join('branches', 'branches.town', '<>', 'payments.reference')->select('payments.*'));
        $this->assertStringContainsString('more than once', $download->failure);
    }

    public function test_a_scope_of_the_model_that_selects_columns_does_not_get_in_the_way(): void
    {
        $this->payments();
        Payment::addGlobalScope('short', fn ($query) => $query->select('payments.id', 'payments.reference'));
        try {
            $this->assertCount(10, $this->lines($this->export(fn () => Payment::query())));
        } finally {
            Payment::clearBootedModels();
            Payment::setAllGlobalScopes([]);
        }
    }

    // 2. the formulas of XlsxWriter

    private function withWorkbook(string $path, string $inside): string
    {
        $zip = new ZipArchive();
        $zip->open($path);
        $zip->addFromString('xl/workbook.xml', str_replace('<sheets>', $inside.'<sheets>', $zip->getFromName('xl/workbook.xml')));
        $zip->close();

        return $path;
    }

    private function load(string $path, string $import = ImportCustomers::class): SheetUpload
    {
        $upload = Sheetload::queue($path, $import, again: true);
        $this->run1();

        return $upload->refresh();
    }

    public function test_a_nought_that_waits_to_be_worked_out_is_no_result(): void
    {
        $rows = [self::HEADINGS, ['A', 'One', new Formula('><f>100+50</f><v>0</v>')]];
        foreach (['1', 'true'] as $on) {
            $upload = $this->load($this->withWorkbook($this->workbook(['S' => $rows]), '<calcPr calcId="124519" fullCalcOnLoad="'.$on.'"/>'));
            $this->assertSame(['failed', 2, 'Sheet "S": Cell C2 holds a formula without a saved result. Open the file in Excel, save it and send it again.'], [$upload->status, $upload->failed_row, $upload->failure]);
        }
        $this->assertSame([], $this->codes());
    }

    public function test_a_nought_is_a_nought_where_nothing_waits(): void
    {
        foreach (['', '<calcPr calcId="191029"/>', '<calcPr fullCalcOnLoad="0"/>', '<calcPr fullCalcOnLoad="false"/>'] as $inside) {
            DB::table('customers')->delete();
            $this->assertNull($this->load($this->withWorkbook($this->workbook(['S' => [self::HEADINGS, ['A', 'One', new Formula('><f>1-1</f><v>0</v>')]]]), $inside))->failure);
            $this->assertEquals([0], DB::table('customers')->pluck('balance')->all());
        }
    }

    public function test_what_else_such_a_workbook_holds_loads(): void
    {
        $upload = $this->load($this->withWorkbook($this->workbook(['S' => [self::HEADINGS,
            ['A', 'One', 0], ['B', 'Two', new Formula('><f>100+50</f><v>150</v>')], ['C', new Formula(' t="str"><f>"0"</f><v>0</v>'), 1]]]), '<calcPr fullCalcOnLoad="1"/>'));
        $this->assertNull($upload->failure);
        $this->assertEquals([0, 150, 1], DB::table('customers')->orderBy('code')->pluck('balance')->all());
        $this->assertSame('0', DB::table('customers')->where('code', 'C')->value('name'));
    }

    // 3. dates counted from 1904

    private const FROM_1904 = 'This workbook counts its dates from 1904, so each would be loaded 1,462 days too early.';

    public function test_a_workbook_that_counts_from_1904_is_refused(): void
    {
        foreach (OnBadRow::cases() as $mode) {
            ImportCustomers::$onBad = $mode;
            foreach (['1', 'true'] as $on) {
                $upload = $this->load($this->withWorkbook($this->sheet([['A', 'One', 1, 44538]]), '<workbookPr date1904="'.$on.'"/>'));
                $this->assertSame('failed', $upload->status);
                $this->assertStringStartsWith(self::FROM_1904, $upload->failure);
                $this->assertStringContainsString('1904 date system', $upload->failure);
            }
        }
        $this->assertSame([], $this->codes());

        foreach (['<workbookPr date1904="0"/>', '<workbookPr date1904="false"/>', '<workbookPr defaultThemeVersion="124226"/>'] as $i => $inside) {
            $this->assertNull($this->load($this->withWorkbook($this->sheet([['A'.$i, 'One', 1, 46000]]), $inside))->failure);
        }
        $this->assertSame(['2025-12-09'], DB::table('customers')->distinct()->pluck('joined')->map(fn ($date) => substr($date, 0, 10))->all());
    }

    public function test_an_old_excel_file_that_counts_from_1904_is_refused(): void
    {
        if (! class_exists(Spreadsheet::class)) {
            $this->markTestSkipped('phpoffice/phpspreadsheet is not installed.');
        }

        foreach ([Date::CALENDAR_MAC_1904, Date::CALENDAR_WINDOWS_1900] as $calendar) {
            $book = new Spreadsheet();
            $book->setExcelCalendar($calendar);
            $book->getActiveSheet()->fromArray([self::HEADINGS, ['A', 'One', 1, 46000]]);
            (new Xls($book))->save($path = $this->text('', 'old.xls'));
            $upload = $this->load($path);

            if ($calendar === Date::CALENDAR_MAC_1904) {
                $this->assertStringContainsString(self::FROM_1904, (string) $upload->failure);
                $this->assertSame([], $this->codes());
            } else {
                $this->assertNull($upload->failure);
                $this->assertSame(['A'], $this->codes());
            }
            $this->assertSame(Date::CALENDAR_WINDOWS_1900, Date::getExcelCalendar(), 'the setting of the library, which the application shares, is as it was');
        }
    }

    // 4. two rows that disagree in what cannot be seen

    /** @param array<string, string> $casts */
    private function disagree(callable $values, array $casts, array $second = ['A', 'One', 2]): SheetUpload
    {
        ImportCustomers::$onBad = OnBadRow::Refuse;
        ImportCustomers::$conflicts = true;
        ImportOfMoney::$values = $values;
        CustomerWithMoney::$more = $casts;
        DB::table('customers')->delete();

        return $this->load($this->sheet([['A', 'One', 1], $second]), ImportOfMoney::class);
    }

    public function test_objects_are_compared_by_what_is_stored_of_them(): void
    {
        $values = fn (array $row) => ['code' => $row['customer_code'], 'name' => $row['name'], 'balance' => new Money($row['balance'] * 100)];

        $upload = $this->disagree($values, ['balance' => MoneyCast::class]);
        $this->assertSame(['failed', 2], [$upload->status, $upload->rows_bad]);

        $upload = $this->disagree($values, ['balance' => MoneyCast::class], ['A', 'One', 1]);
        $this->assertSame([null, 'done', 1, 1], [$upload->failure, $upload->status, $upload->rows_added, $upload->rows_repeated]);
    }

    public function test_objects_inside_a_list_are_compared_too(): void
    {
        foreach ([fn (int $n) => new DateTimeImmutable('2025-12-0'.$n), fn (int $n) => (object) ['n' => $n]] as $object) {
            $values = fn (array $row) => ['code' => $row['customer_code'], 'name' => ['in' => [$object($row['balance'])]]];
            $this->assertSame(2, $this->disagree($values, ['name' => 'json'])->rows_bad);
            $this->assertNull($this->disagree($values, ['name' => 'json'], ['A', 'One', 1])->failure);
        }
    }

    public function test_what_cannot_be_compared_stops_the_file(): void
    {
        // no cast: nothing says how it is stored
        $upload = $this->disagree(fn ($row) => ['code' => $row['customer_code'], 'name' => 'x', 'balance' => new Money($row['balance'])], []);
        $this->assertSame(['failed', []], [$upload->status, $this->codes()]);
        $this->assertStringContainsString('refusesConflictingRows() cannot compare "balance"', $upload->failure);

        // stored otherwise each time, so two that are the same would look different
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $upload = $this->disagree(fn ($row) => ['code' => $row['customer_code'], 'name' => (object) ['a' => 1]], ['name' => 'encrypted:object'], ['A', 'One', 1]);
        $this->assertStringContainsString('refusesConflictingRows() cannot compare "name"', $upload->failure);

        // a text is compared as map() gives it, whatever is stored of it
        $secret = fn ($row) => ['code' => $row['customer_code'], 'name' => 'secret '.$row['balance']];
        $this->assertNull($this->disagree($secret, ['name' => 'hashed'], ['A', 'One', 1])->failure);
        $this->assertSame(2, $this->disagree($secret, ['name' => 'hashed'])->rows_bad);
    }

    // 5. and 6. what is an amount

    public function test_only_the_code_of_a_currency_goes_with_an_amount(): void
    {
        foreach (['JAN 2025', 'PEF 001', 'OWE 500', '500 OWE', 'ABC1,500', 'XXX 5', 'ngn 5'] as $text) {
            $this->assertNull(Number::clean($text), $text);
        }
        foreach (['NGN 1,500', '1,500 NGN', 'USD1,500', 'GBP 1,500', 'XOF 1,500', '₵1,500', 'GHS 1,500'] as $text) {
            $this->assertSame('1500', Number::clean($text), $text);
        }
    }

    public function test_an_import_does_not_take_a_month_for_an_amount(): void
    {
        ImportCustomers::$rules = ['balance' => 'numeric'];
        $upload = $this->load($this->sheet([['A', 'One', 'JAN 2025']]));
        $this->assertSame(['failed', []], [$upload->status, $this->codes()]);
    }

    public function test_the_application_can_change_the_currencies(): void
    {
        config(['sheetload.currencies' => [...Number::CURRENCIES, 'GHC', 'Rs.']]);
        $this->assertSame(['5', '1500', '5'], [Number::clean('GHC 5'), Number::clean('Rs. 1,500'), Number::clean('NGN 5')]);
        config(['sheetload.currencies' => ['NGN']]);
        $this->assertSame(['5', null, '5'], [Number::clean('NGN 5'), Number::clean('TOP 5'), Number::clean('₦5')]);
        config(['sheetload.currencies' => []]);
        $this->assertSame([null, '5'], [Number::clean('NGN 5'), Number::clean('₦5')]);
    }

    public function test_the_minus_sign_of_typesetters_is_a_minus(): void
    {
        foreach (["\u{2212}₦1,500.00" => '-1500.00', "₦\u{2212}1,500" => '-1500', "\u{2212} 1,500" => '-1500', "\u{2212}5" => '-5'] as $text => $number) {
            $this->assertSame($number, Number::clean($text), $text);
        }
        $this->assertNull(Number::clean("\u{2212}-5"));
        $this->assertNull(Number::clean("(\u{2212}5)"));
        $this->assertSame(-1500.5, Number::parse("\u{2212}1,500.50"));
    }
}
