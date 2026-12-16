<?php

namespace Tekkenking\Sheetload\Tests;

use DateTimeImmutable;
use Error;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tekkenking\Sheetload\Events\ExportFailed;
use Tekkenking\Sheetload\Events\ExportQueued;
use Tekkenking\Sheetload\Events\ExportReady;
use Tekkenking\Sheetload\OnBadRow;
use Tekkenking\Sheetload\OneRun;
use Tekkenking\Sheetload\SheetDownload;
use Tekkenking\Sheetload\Sheetload;
use Tekkenking\Sheetload\SheetloadException;
use Tekkenking\Sheetload\XlsxReader;
use Tekkenking\Sheetload\XlsxWriter;

class ExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ExportCustomers::reset();
    }

    private function add(int $from, int $to): void
    {
        DB::table('customers')->insert(array_map(fn (int $n) => ['code' => sprintf('%05d', $n), 'name' => 'Customer '.$n, 'balance' => $n + 0.5, 'joined' => '2025-12-09'], range($from, $to)));
    }

    private function write(string $name = 'Customers.xlsx', array $options = []): SheetDownload
    {
        $download = Sheetload::export(ExportCustomers::class, $name, $options);
        Artisan::call('sheetload:export');

        return $download->refresh();
    }

    /** @return array<string, list<array>> sheet => rows */
    private function read(SheetDownload $download): array
    {
        $sheets = [];
        foreach ((new XlsxReader(Storage::disk('local')->path($download->path)))->sheets() as $name => $rows) {
            $sheets[$name] = array_values(iterator_to_array($rows));
        }

        return $sheets;
    }

    /** @return list<int> the numbers in the codes of a .csv export */
    private function exported(SheetDownload $download): array
    {
        $lines = explode("\r\n", trim(Storage::disk('local')->get($download->path)));

        return array_map(fn (string $line) => (int) str_getcsv($line, escape: '')[0], array_slice($lines, 1));
    }

    public function test_an_export_is_queued_then_written_in_blocks(): void
    {
        config(['sheetload.block' => 100]);
        $this->add(1, 250);
        $download = Sheetload::export(ExportCustomers::class, 'Customers March.xlsx', ['user_id' => 5]);
        $this->assertSame(['waiting', 0, null, ['user_id' => 5]], [$download->status, $download->percent(), $download->download(), $download->options]);

        $seen = [];
        $map = ExportCustomers::$map;
        ExportCustomers::$map = function ($customer) use ($map, &$seen) {
            $seen[] = SheetDownload::first()->percent();

            return $map($customer);
        };
        Artisan::call('sheetload:export');
        $download->refresh();
        $this->assertSame(['done', 250, 250, 250, 100, null], [$download->status, $download->rows_total, $download->rows_read, $download->rows_written, $download->percent(), $download->failure]);
        $this->assertSame([0, 40, 80], array_values(array_unique($seen)));

        $sheets = $this->read($download);
        $this->assertSame(['Customers  all  2026'], array_keys($sheets));
        $this->assertCount(251, $sheets['Customers  all  2026']);
        $this->assertSame([[1 => 'Code', 'Name', 'Balance', 'Joined'], [1 => '00001', 'Customer 1', 1.5, 46000]], array_slice($sheets['Customers  all  2026'], 0, 2));

        $response = $download->download();
        $this->assertStringContainsString('Customers March.xlsx', $response->headers->get('content-disposition'));
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('content-type'));
        $this->assertSame(['done 250'], ExportCustomers::$told);
        $this->assertSame([], glob(sys_get_temp_dir().'/sheetload-export-*'), 'nothing left behind');
    }

    /** @return array<string, array{mixed, mixed, string, 3?: string}> value, in .xlsx, in .csv */
    public static function cells(): array
    {
        return [
            'a code' => ['00123', '00123', '00123'],
            'a number' => [1234.5, 1234.5, '1234.5'],
            'a number of 15 digits' => [123456789012.34, 123456789012.34, '123456789012.34'],
            'an account number' => [1234567890123456789, '1234567890123456789', '1234567890123456789'],
            'nought' => [0, 0, '0'],
            'true' => [true, true, '1'],
            'a day' => [new DateTimeImmutable('2025-12-09'), 46000, '2025-12-09'],
            'a moment' => [new DateTimeImmutable('2025-12-09 18:00:00 Africa/Lagos'), 46000.75, '2025-12-09 18:00:00'],
            'a day Excel does not know' => [new DateTimeImmutable('1850-03-01'), '1850-03-01', '1850-03-01'],
            'a formula' => ['=HYPERLINK("http://x")', '=HYPERLINK("http://x")', '\'=HYPERLINK("http://x")'],
            'a negative number as text' => ['-5.00', '-5.00', '-5.00'],
            'a phone number' => ['+2348031234567', '+2348031234567', '+2348031234567'],
            'marks of XML' => ['a < b & "c" > \'d\'', 'a < b & "c" > \'d\'', 'a < b & "c" > \'d\''],
            'spaces and lines' => ["  two\r\nlines ", "  two\nlines ", "  two\r\nlines "],
            'what XML cannot hold' => ["a\x07b_x0041_", "a\x07b_x0041_", "a\x07b_x0041_"],
            'not Unicode' => ["Caf\xE9", 'Caf?', 'Caf?'],
            'other letters' => ['₦5,000 東京 😀', '₦5,000 東京 😀', '₦5,000 東京 😀'],
            'an enum' => [OnBadRow::Skip, 'Skip', 'Skip'],
            'endless' => [INF, null, ''],
            'nothing' => [null, null, ''],
            'empty' => ['', null, ''],
        ];
    }

    #[DataProvider('cells')]
    public function test_every_kind_of_cell(mixed $value, mixed $xlsx, string $csv): void
    {
        $this->add(1, 1);
        ExportCustomers::$headings = ['Value', 'End'];
        ExportCustomers::$map = fn () => [$value, 'end'];

        $row = current($this->read($this->write()))[1];
        $this->assertSame([$xlsx, 'end'], [$row[1] ?? null, $row[2]]);

        $stream = fopen(Storage::disk('local')->path($this->write('x.csv')->path), 'r');
        $this->assertSame("\xEF\xBB\xBFValue,End\r\n", fgets($stream));
        $this->assertSame([$csv, 'end'], fgetcsv($stream, escape: ''));
    }

    public function test_texts_become_numbers_in_the_columns_named_for_it(): void
    {
        $this->add(1, 1);
        ExportCustomers::$headings = ['Code', 'Amount', 'Count'];
        $write = function (mixed $amount, string $name = 'x.xlsx') {
            ExportCustomers::$map = fn () => ['00123', $amount, '7'];

            return $this->write($name);
        };
        $this->assertSame(['00123', '5000.50', '7'], array_values(current($this->read($write('5000.50')))[1]), 'off unless asked');

        ExportCustomers::$numbers = ['Amount', 'Count'];
        foreach ([['5000.50', 5000.5], ['-12', -12], ['0', 0], ['0.00', 0], [3.25, 3.25], [8, 8], [null, null], ['', null], ['12345678901234.56', '12345678901234.56'], ['1234567890123456', '1234567890123456'], ['123456789012.300000', 123456789012.3]] as [$amount, $expected]) {
            $row = current($this->read($write($amount)))[1];
            $this->assertSame(['00123', $expected, 7], [$row[1], $row[2] ?? null, $row[3]], var_export($amount, true));
        }
        $this->assertStringContainsString("\r\n00123,5000.50,7\r\n", Storage::disk('local')->get($write('5000.50', 'x.csv')->path), 'a .csv has no types: nothing to change');

        foreach ([
            '1,500' => 1500, '1,234,567.89' => 1234567.89, ' 1,500.00 ' => 1500, '-1,500' => -1500, '(1,500.50)' => -1500.5, '₦1,500' => 1500, '-₦1,500' => -1500, '₦-1,500' => -1500, '(₦1,500)' => -1500, '$ 12.50' => 12.5,
            'NGN 1,500' => 1500, '1,500 NGN' => 1500, "1\u{A0}500" => 1500, '1 234 567' => 1234567, '1,50,000' => 150000, '₦1,234,567,890,123,456' => '1234567890123456',
        ] as $text => $expected) {
            $this->assertSame($expected, current($this->read($write((string) $text)))[1][2], (string) $text);
        }
        $this->assertStringContainsString("\r\n00123,1500.00,7\r\n", Storage::disk('local')->get($write('₦1,500.00', 'x.csv')->path));

        // what could be two numbers, or none
        foreach (['1,50', '1.500,00', '1,5000', '12,5OO', 'N/A', '15%', '1-2', '(5', '₦', '-(5)', '(-5)', '1,500 000'] as $text) {
            foreach (['x.xlsx', 'x.csv'] as $name) {
                $this->assertSame('"'.$text.'" under "Amount" is not clearly a number.', $write($text, $name)->failure);
            }
        }

        Exceptions::fake();
        ExportCustomers::$numbers = ['Amuont'];
        $this->assertStringContainsString('numbers() names "Amuont"', $write('1')->failure);
        Exceptions::assertReportedCount(1);
    }

    public function test_another_library_reads_the_workbook_the_same(): void
    {
        if (! class_exists(Xlsx::class)) {
            $this->markTestSkipped('phpoffice/phpspreadsheet is not installed.');
        }
        $this->add(1, 600);
        $book = (new Xlsx())->load(Storage::disk('local')->path($this->write()->path));
        $sheet = $book->getActiveSheet();
        $this->assertSame([601, 'D', 'A2'], [$sheet->getHighestRow(), $sheet->getHighestColumn(), $sheet->getFreezePane()]);
        $this->assertSame(['00600', 'Customer 600', 600.5, 46000], [(string) $sheet->getCell('A601')->getValue(), (string) $sheet->getCell('B601')->getValue(), $sheet->getCell('C601')->getValue(), (int) $sheet->getCell('D601')->getValue()]);
        $this->assertTrue(Date::isDateTime($sheet->getCell('D601')));
        $this->assertSame('2025-12-09', $sheet->getCell('D601')->getFormattedValue());
        $this->assertTrue($sheet->getStyle('A1')->getFont()->getBold());
        $this->assertGreaterThan(12, $sheet->getColumnDimension('D')->getWidth(), 'wide enough for a date: Excel shows #### otherwise');
    }

    public function test_what_is_exported_can_be_imported(): void
    {
        $this->add(1, 5);
        ExportCustomers::$headings = self::HEADINGS;
        foreach (['x.xlsx', 'x.csv'] as $i => $name) {
            $path = Storage::disk('local')->path($this->write($name)->path);
            $before = DB::table('customers')->orderBy('code')->get(['code', 'name', 'balance'])->all();
            DB::table('customers')->delete();
            Sheetload::queue($path, $i === 0 ? ImportCustomers::class : ImportOfExport::class);
            $this->run1();
            $this->assertNull($this->upload($i + 1)->failure);
            $this->assertEquals($before, DB::table('customers')->orderBy('code')->get(['code', 'name', 'balance'])->all());
        }
    }

    public function test_more_rows_than_a_sheet_holds_go_on_in_another(): void
    {
        $folder = sys_get_temp_dir().'/sheetload-writer-'.uniqid();
        foreach ([0 => [1], 3 => [4], 4 => [4, 2], 7 => [4, 4, 2]] as $count => $expected) {
            mkdir($folder);
            $writer = new XlsxWriter($folder, ['N'], str_repeat('Long name ', 4), rows: 4);
            for ($n = 1; $n <= $count; $n++) {
                $writer->row([$n]);
            }
            $sheets = [];
            foreach ((new XlsxReader($writer->finish()))->sheets() as $name => $rows) {
                $this->assertLessThanOrEqual(31, mb_strlen($name));
                $sheets[$name] = array_map(fn (array $row) => $row[1], iterator_to_array($rows));
            }
            $this->assertSame($expected, array_map(count(...), array_values($sheets)));
            $this->assertSame(array_fill(0, count($expected), 'N'), array_column($sheets, 1));
            $this->assertSame($count === 0 ? [] : range(1, $count), array_merge(...array_map(fn (array $rows) => array_slice($rows, 1), array_values($sheets))));
            array_map(unlink(...), glob($folder.'/*'));
            rmdir($folder);
        }
        $this->assertSame(1048576, XlsxWriter::ROWS);
    }

    public function test_no_rows_give_a_file_with_headings(): void
    {
        $this->assertSame([[1 => 'Code', 'Name', 'Balance', 'Joined']], current($this->read($this->write())));
        $this->assertSame("\xEF\xBB\xBFCode,Name,Balance,Joined\r\n", Storage::disk('local')->get($this->write('x.csv')->path));
        $this->assertSame(100, SheetDownload::first()->percent());
    }

    public function test_a_csv_for_another_program(): void
    {
        ExportCustomers::$forExcel = false;
        ExportCustomers::$map = fn ($customer) => ['=1', $customer->name, null, null];
        $this->add(1, 1);
        $this->assertSame("Code,Name,Balance,Joined\r\n=1,\"Customer 1\",,\r\n", Storage::disk('local')->get($this->write('x.csv')->path));
    }

    public function test_changes_meanwhile_neither_repeat_nor_lose_a_row(): void
    {
        config(['sheetload.block' => 10]);
        $this->add(1, 50);
        $map = ExportCustomers::$map;
        ExportCustomers::$map = function ($customer) use ($map) {
            if ($customer->code === '00015') {
                DB::table('customers')->whereIn('code', ['00003', '00004', '00005', '00040'])->delete();
                $this->add(51, 60);
            }

            return $map($customer);
        };
        $this->assertSame(array_values(array_diff(range(1, 50), [40])), $this->exported($this->write('x.csv')), 'what was there when it started');
    }

    public function test_conditions_with_or_keep_their_meaning(): void
    {
        config(['sheetload.block' => 3]);
        $this->add(1, 20);
        ExportCustomers::$query = fn ($export) => Customer::where('code', '<=', '00005')->orWhere('name', 'Customer 9')->orWhereRaw('code > ?', [$export->download->options['after']]);
        $download = $this->write('x.csv', ['after' => '00015']);
        $this->assertSame([1, 2, 3, 4, 5, 9, 16, 17, 18, 19, 20], $this->exported($download));
        $this->assertSame([11, 11], [$download->rows_total, $download->rows_read]);
    }

    /** @return array<string, array{callable, string}> */
    public static function badQueries(): array
    {
        return [
            'order' => [fn () => Customer::orderBy('name'), 'no order'],
            'limit' => [fn () => Customer::limit(5), 'no order, limit'],
            'union' => [fn () => Customer::where('id', 1)->union(Customer::where('id', 2)), 'union'],
            'no key' => [fn () => Customer::select('code', 'name'), 'does not select the key'],
            'a join that repeats' => [fn () => Customer::join('notes', 'notes.customer_id', '=', 'customers.id')->select('customers.*'), 'more than once'],
        ];
    }

    #[DataProvider('badQueries')]
    public function test_a_query_that_would_lose_rows_is_refused(callable $query, string $says): void
    {
        Exceptions::fake();
        $this->add(1, 4);
        Schema::create('notes', fn ($table) => $table->unsignedBigInteger('customer_id'));
        $ids = DB::table('customers')->orderBy('id')->pluck('id');
        DB::table('notes')->insert([['customer_id' => $ids[0]], ['customer_id' => $ids[1]], ['customer_id' => $ids[1]], ['customer_id' => $ids[2]]]);
        config(['sheetload.block' => 2]);      // the second note of the second customer is just past the block
        ExportCustomers::$query = $query;
        $download = $this->write();
        $this->assertSame('failed', $download->status);
        $this->assertStringContainsString($says, $download->failure);
        $this->assertNull($download->path);
        Exceptions::assertReportedCount(1);
    }

    public function test_rows_passed_over_and_rows_that_do_not_fit(): void
    {
        Exceptions::fake();
        $this->add(1, 3);
        ExportCustomers::$map = fn ($customer) => $customer->code === '00002' ? null : [$customer->code, 'x', 1, null];
        $download = $this->write('x.csv');
        $this->assertSame([[1, 3], 3, 2], [$this->exported($download), $download->rows_read, $download->rows_written]);

        ExportCustomers::$map = fn () => ['a', 'b'];
        $this->assertStringContainsString('2 cells, and there are 4 headings', $this->write()->failure);
        ExportCustomers::$map = fn () => ['a', 'b', ['c'], null];
        $this->assertStringContainsString('a cell that is array', $this->write()->failure);
        Exceptions::assertReportedCount(2);

        ExportCustomers::$map = fn () => ['a', str_repeat('é', 32767), 1, null];
        $this->assertSame('done', $this->write()->status);
        ExportCustomers::$map = fn () => ['a', str_repeat('é', 32768), 1, null];
        $this->assertStringContainsString('"Name" holds a text of 32,768 characters', $this->write()->failure);
        $this->assertSame('done', $this->write('x.csv')->status);
        Exceptions::assertReportedCount(2);
    }

    public function test_an_export_that_fails_can_be_tried_again(): void
    {
        Exceptions::fake();
        $this->add(1, 2);
        $map = ExportCustomers::$map;
        ExportCustomers::$map = fn () => DB::table('no_such_table')->where('name', 'Secret Person')->get();
        $download = $this->write();
        $this->assertSame('failed', $download->status);
        $this->assertStringContainsString('no_such_table', $download->failure);
        $this->assertStringNotContainsString('Secret', $download->failure);
        $this->assertStringStartsWith('failed The database', ExportCustomers::$told[0]);
        Exceptions::assertReportedCount(1);

        ExportCustomers::$map = $map;
        $this->assertTrue($download->retry());
        $this->assertFalse($download->retry());
        Artisan::call('sheetload:export');
        $this->assertSame(['done', null, 2], [$download->refresh()->status, $download->failure, $download->rows_written]);
    }

    public function test_an_export_cut_short_starts_again_and_is_given_up_in_the_end(): void
    {
        $this->add(1, 3);
        $download = Sheetload::export(ExportCustomers::class, 'x.csv');
        $download->update(['status' => 'writing', 'attempts' => 1, 'rows_read' => 2, 'rows_written' => 2]);      // as a crash leaves it
        $left = sys_get_temp_dir().'/sheetload-export-'.md5(base_path().'|'.DB::connection()->getDatabaseName()).'-1';
        mkdir($left);
        file_put_contents($left.'/export.csv', 'private');

        Artisan::call('sheetload:export');
        $this->assertSame(['done', 3, [1, 2, 3]], [$download->refresh()->status, $download->rows_written, $this->exported($download)]);
        $this->assertDirectoryDoesNotExist($left);

        $download->update(['status' => 'writing', 'attempts' => 3]);
        mkdir($left);
        Artisan::call('sheetload:export');
        $this->assertStringContainsString('cut short 3 times', $download->refresh()->failure);
        $this->assertDirectoryDoesNotExist($left);
    }

    public function test_a_second_run_that_slips_past_the_lock_leaves_one_file(): void
    {
        $this->add(1, 3);
        $map = ExportCustomers::$map;
        ExportCustomers::$map = function ($customer) use ($map) {
            SheetDownload::query()->update(['attempts' => 2]);      // the other run has begun

            return $map($customer);
        };
        $this->assertSame('writing', $this->write()->status);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], ExportCustomers::$told);
    }

    public function test_imports_and_exports_do_not_wait_for_each_other(): void
    {
        config(['database.connections.other' => config('database.connections.testing')]);
        $this->add(1, 1);
        $download = Sheetload::export(ExportCustomers::class, 'x.csv');
        $this->assertTrue((new OneRun(DB::connection('other'), 'export'))->attempt(function () {
            Artisan::call('sheetload:export');
            $this->assertStringContainsString('another run is writing', Artisan::output());
        }));
        $this->assertTrue((new OneRun(DB::connection('other')))->attempt(function () use ($download) {
            Artisan::call('sheetload:export');
            $this->assertSame('done', $download->refresh()->status);
        }));
    }

    public function test_events_and_a_listener_that_fails(): void
    {
        Exceptions::fake();
        $heard = [];
        foreach ([ExportQueued::class, ExportReady::class, ExportFailed::class] as $event) {
            Event::listen($event, function (object $event) use (&$heard) {
                $heard[] = class_basename($event).' '.unserialize(serialize($event))->download->status;

                throw new RuntimeException('the mail server is down');
            });
        }
        $this->assertSame('done', $this->write()->status);
        ExportCustomers::$query = fn () => throw new Error('a mistake');
        $this->assertSame('failed', $this->write()->status);
        $this->assertSame(['ExportQueued waiting', 'ExportReady done', 'ExportQueued waiting', 'ExportFailed failed'], $heard);
        Exceptions::assertReportedCount(5);
    }

    public function test_files_are_deleted_after_their_days(): void
    {
        $download = $this->write();
        $path = $download->path;
        $this->travel(6)->days();
        $this->artisan('sheetload:clean')->assertSuccessful();
        Storage::disk('local')->assertExists($path);
        $this->travel(2)->days();
        $this->artisan('sheetload:clean')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(['done', null, null], [$download->refresh()->status, $download->path, $download->download()]);
    }

    public function test_what_cannot_be_exported_is_refused_at_once(): void
    {
        foreach ([[ExportCustomers::class, 'x.xls', 'ends in neither'], [ExportCustomers::class, 'x', 'ends in neither'], [ImportCustomers::class, 'x.csv', 'must extend']] as [$export, $name, $says]) {
            try {
                Sheetload::export($export, $name);
                $this->fail($name);
            } catch (SheetloadException $e) {
                $this->assertStringContainsString($says, $e->getMessage());
            }
        }
        $this->assertSame(0, SheetDownload::count());
    }

    public function test_the_schedule_writes_exports_every_minute(): void
    {
        $events = array_filter(app(Schedule::class)->events(), fn ($event) => str_contains((string) $event->command, 'sheetload:export'));
        $this->assertSame(['* * * * *'], array_values(array_map(fn ($event) => $event->expression, $events)));
    }
}
