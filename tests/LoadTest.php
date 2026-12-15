<?php

namespace Tekkenking\Sheetload\Tests;

use Error;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PHPUnit\Framework\Attributes\DataProvider;
use Tekkenking\Sheetload\AlreadyUploaded;
use Tekkenking\Sheetload\ExcelDate;
use Tekkenking\Sheetload\OnDuplicate;
use Tekkenking\Sheetload\OneRun;
use Tekkenking\Sheetload\Sheetload;
use Tekkenking\Sheetload\SheetloadException;
use Tekkenking\Sheetload\XlsxReader;
use ZipArchive;

class LoadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ImportCustomers::$duplicate = OnDuplicate::Skip;
        ImportCustomers::$unique = ['code'];
        ImportCustomers::$onRow = null;
        ImportCustomers::$ignores = false;
        ImportCustomers::$seen = [];
    }

    public function test_a_file_is_queued_then_loaded_in_blocks(): void
    {
        config(['sheetload.block' => 100]);
        $file = new UploadedFile($this->sheet([...$this->customers(1, 250), ['TOTAL', null, 99]]), 'March customers.xlsx', null, null, true);

        $upload = Sheetload::queue($file, ImportCustomers::class, ['user_id' => 5]);
        $this->assertSame(['waiting', 'March customers.xlsx', ['user_id' => 5]], [$upload->status, $upload->name, $upload->options]);
        $this->assertSame(0, DB::table('customers')->count());

        DB::enableQueryLog();
        $this->run1();
        $this->assertLessThan(30, count(DB::getQueryLog()), '250 rows in three blocks, not a statement for each row');

        $upload->refresh();
        $this->assertSame(['done', 251, 250, 0], [$upload->status, $upload->rows_read, $upload->rows_added, $upload->rows_repeated]);
        $first = DB::table('customers')->where('code', 'C00001')->first();
        $this->assertSame('Customer 1', $first->name);
        $this->assertEquals(1.5, $first->balance);
        $this->assertStringStartsWith('2025-12-09', $first->joined);
        $this->assertNotNull($first->created_at);
        $this->assertTrue($upload->fileExists());
    }

    public function test_the_same_file_is_taken_once_unless_asked(): void
    {
        $path = $this->sheet($this->customers(1, 3));
        Sheetload::queue($path, ImportCustomers::class);

        try {
            Sheetload::queue($path, ImportCustomers::class);
            $this->fail('The second sending should be refused.');
        } catch (AlreadyUploaded $e) {
            $this->assertSame(1, $e->upload->id);
        }

        $this->assertSame(2, Sheetload::queue($path, ImportCustomers::class, again: true)->id);
        $this->run1();
        $this->assertCount(3, $this->codes());
        $this->assertSame([0, 3], [$this->upload(2)->rows_added, $this->upload(2)->rows_repeated]);
    }

    public function test_repeated_rows_are_skipped_or_update_the_record(): void
    {
        Sheetload::queue($this->sheet([['A', 'First', 1], ['B', 'Bee', 2], ['A', 'Again', 3]]), ImportCustomers::class);
        $this->run1();
        $this->assertSame(['First', 'Bee'], DB::table('customers')->orderBy('code')->pluck('name')->all());
        $this->assertSame([2, 1], [$this->upload()->rows_added, $this->upload()->rows_repeated]);
        $id = DB::table('customers')->where('code', 'A')->value('id');

        Sheetload::queue($this->sheet([['A', 'Skipped', 9], ['C', 'Sea', 4]]), ImportCustomers::class);
        $this->run1();
        $this->assertSame(['First', 'Bee', 'Sea'], DB::table('customers')->orderBy('code')->pluck('name')->all());
        $this->assertSame([1, 1], [$this->upload(2)->rows_added, $this->upload(2)->rows_repeated]);

        ImportCustomers::$duplicate = OnDuplicate::Update;
        DB::table('customers')->update(['created_at' => '2020-01-01 00:00:00']);
        Sheetload::queue($this->sheet([['A', 'Older', 5], ['A', 'Newest', 6]]), ImportCustomers::class);
        $this->run1();
        $a = DB::table('customers')->where('code', 'A')->first();
        $this->assertSame([$id, 'Newest', '2020-01-01 00:00:00'], [$a->id, $a->name, $a->created_at]);
        $this->assertCount(3, $this->codes());
    }

    public function test_a_key_of_two_columns(): void
    {
        ImportCustomers::$unique = ['code', 'name'];
        Schema::table('customers', function ($table) {
            $table->dropUnique(['code']);
            $table->unique(['code', 'name']);
        });

        Sheetload::queue($this->sheet([['A', 'x'], ['A', 'y'], ['A', 'x']]), ImportCustomers::class);
        $this->run1();
        Sheetload::queue($this->sheet([['A', 'y'], ['A', 'z']]), ImportCustomers::class);
        $this->run1();

        $this->assertSame(3, DB::table('customers')->count());
        $this->assertSame([1, 1], [$this->upload(2)->rows_added, $this->upload(2)->rows_repeated]);
    }

    public function test_a_table_without_the_unique_index_is_refused_before_anything_is_saved(): void
    {
        Schema::table('customers', fn ($table) => $table->dropUnique(['code']));
        Sheetload::queue($this->sheet($this->customers(1, 3)), ImportCustomers::class);
        $this->run1();

        $this->assertSame('failed', $this->upload()->status);
        $this->assertStringContainsString('needs a unique index on (code)', $this->upload()->failure);
        $this->assertSame([], $this->codes());
    }

    public function test_a_bad_row_stops_the_file_with_its_number_and_the_next_file_is_loaded(): void
    {
        config(['sheetload.block' => 2]);
        $rows = $this->customers(1, 5);
        $rows[3][1] = null;      // row 5 of the sheet has no name
        Sheetload::queue($this->sheet($rows), ImportCustomers::class);
        Sheetload::queue($this->sheet($this->customers(8, 9)), ImportCustomers::class);
        $this->run1();

        $upload = $this->upload();
        $this->assertSame(['failed', 5], [$upload->status, $upload->failed_row]);
        $this->assertStringContainsString('name field is required', $upload->failure);
        $this->assertSame(['C00001', 'C00002', 'C00008', 'C00009'], $this->codes(), 'the block that failed left nothing behind');

        // the file is put right and tried again: it goes on after what was saved
        $rows[3][1] = 'Named now';
        Storage::disk('local')->put($upload->path, file_get_contents($this->sheet($rows)));
        $this->assertTrue($upload->retry());
        $this->assertFalse($upload->retry(), 'it is in line already');
        $this->run1();
        $this->assertSame(['done', 5, 5, 0], [$this->upload()->status, $this->upload()->rows_read, $this->upload()->rows_added, $this->upload()->rows_repeated]);
        $this->assertCount(7, $this->codes());
    }

    public function test_a_run_cut_short_goes_on_where_it_was_and_gives_up_on_a_file_that_always_kills_it(): void
    {
        config(['sheetload.block' => 2]);
        ImportCustomers::$unique = [];      // nothing but the saved place keeps rows from being repeated
        Sheetload::queue($this->workbook(['One' => [['Customer Code', 'Name', 'Balance', 'Joined'], ...$this->customers(1, 3)], 'Two' => [['Customer Code', 'Name', 'Balance', 'Joined'], ...$this->customers(4, 8)]]), ImportCustomers::class);

        // as a crash leaves it: some blocks saved, the rest not, the file still "loading"
        $blocks = 0;
        DB::listen(function ($query) use (&$blocks) {
            if (str_contains($query->sql, 'rows_added') && str_starts_with($query->sql, 'update') && ++$blocks === 4) {
                throw new Error('power cut');
            }
        });
        $this->run1();
        $this->assertSame(5, DB::table('customers')->count());
        $this->assertSame([1, 3], [$this->upload()->sheet, $this->upload()->row]);
        $this->upload()->update(['status' => 'loading']);

        $this->run1();
        $this->assertSame('done', $this->upload()->status);
        $this->assertSame(array_column($this->customers(1, 8), 0), $this->codes());

        $this->upload()->update(['status' => 'loading', 'attempts' => 3]);
        $this->run1();
        $this->assertSame('failed', $this->upload()->status);
        $this->assertStringContainsString('cut short 3 times', $this->upload()->failure);
    }

    public function test_one_run_at_a_time(): void
    {
        Sheetload::queue($this->sheet($this->customers(1, 2)), ImportCustomers::class);

        config(['database.connections.other' => config('database.connections.testing')]);
        $this->assertTrue((new OneRun(DB::connection('other')))->attempt(function () {
            $this->assertStringContainsString('another run is loading', $this->run1());
            $this->assertSame([], $this->codes());
        }));

        $this->run1();
        $this->assertCount(2, $this->codes());
    }

    public function test_a_second_run_that_slips_past_the_lock_saves_nothing_twice(): void
    {
        config(['sheetload.block' => 2]);
        ImportCustomers::$unique = [];
        Sheetload::queue($this->sheet($this->customers(1, 6)), ImportCustomers::class);
        ImportCustomers::$onRow = function (array $row) {
            if ($row['customer_code'] === 'C00004') {      // meanwhile the other run has saved rows 4 and 5 of the sheet
                DB::table('customers')->insert([['code' => 'C00003', 'name' => 'x'], ['code' => 'C00004', 'name' => 'x']]);
                DB::table('sheet_uploads')->update(['row' => 5]);
            }
        };

        $this->run1();
        $this->assertSame(['C00001', 'C00002', 'C00003', 'C00004'], $this->codes());
        $this->assertSame('loading', $this->upload()->status);
    }

    public function test_what_is_not_a_workbook_is_refused_and_a_damaged_one_is_not_taken_for_a_finished_one(): void
    {
        $text = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        file_put_contents($text, 'hello');
        try {
            Sheetload::queue($text, ImportCustomers::class);
            $this->fail('Not a workbook.');
        } catch (SheetloadException $e) {
            $this->assertStringContainsString('.xlsx', $e->getMessage());
        } finally {
            unlink($text);
        }

        $path = $this->sheet($this->customers(1, 50));
        $zip = new ZipArchive();
        $zip->open($path);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->addFromString('xl/worksheets/sheet1.xml', substr($xml, 0, strrpos($xml, '<row ') + 30));
        $zip->close();
        Sheetload::queue($path, ImportCustomers::class);
        $this->run1();
        $this->assertSame('failed', $this->upload()->status);
        $this->assertStringContainsString('damaged', $this->upload()->failure);
        $this->assertSame([], $this->codes());
    }

    public function test_a_database_error_does_not_show_other_rows(): void
    {
        Sheetload::queue($this->sheet([['A', 'Secret Person']]), ImportCustomers::class);
        Schema::table('customers', fn ($table) => $table->dropColumn('balance'));
        $this->run1();
        $this->assertStringContainsString('balance', $this->upload()->failure);
        $this->assertStringNotContainsString('Secret Person', $this->upload()->failure);
    }

    public function test_cells_are_read_as_stored(): void
    {
        $path = $this->workbook(['S' => [['a', ' padded ', '=not a formula', '00123', null, 1.5], ['x & y']]], 'odd #1 50%.xlsx', shared: false);
        $sheets = iterator_to_array((new XlsxReader($path))->sheets());
        $this->assertSame([1 => 'a', 2 => ' padded ', 3 => '=not a formula', 4 => '00123', 6 => 1.5], $sheets['S']->current());
    }

    public function test_shared_texts_in_every_shape(): void
    {
        $plain = '<si><t>one</t></si><si/><si><t xml:space="preserve"> two </t></si><si><t></t></si><si><r><rPr><b/></rPr><t>bo</t></r><r><t>ld &amp; _x0041_</t></r></si><si><t>a &gt; </t></si>';
        $expected = ['one', '', ' two ', '', 'bold & A', 'a > '];
        $shapes = [
            'quick' => [$plain, $expected],
            'line breaks' => [str_replace(['><', "<t>\n  </t>"], [">\n  <", '<t></t>'], $plain), $expected],
            'pronounced' => [$plain.'<si><t>東京</t><rPh sb="0" eb="2"><t>トウキョウ</t></rPh></si>', [...$expected, '東京']],
        ];

        foreach ($shapes as $shape => [$items, $texts]) {
            $path = $this->workbook(['S' => [array_map(fn (int $n) => 'text '.$n, range(1, count($texts)))]], uniqid().'.xlsx');
            $zip = new ZipArchive();
            $zip->open($path);
            $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?>'."\n".'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$items.'</sst>');
            $zip->close();

            $sheets = iterator_to_array((new XlsxReader($path))->sheets());
            $this->assertSame($texts, array_values($sheets['S']->current()), $shape);
        }
    }

    /** @return array<string, array{string, 1?: string|null}> */
    public static function csvFiles(): array
    {
        $rows = "Customer Code,Name,Balance,Joined\r\n00123,\"Ade, Ltd\",1.5,09/12/2025\r\n\r\n00124,\"said \"\"hi\"\"\nthere\",,\r\nC9,12\" pipe,2,\r\n";

        return [
            'comma' => [$rows],
            'byte order mark, no last line end' => ["\xEF\xBB\xBF".rtrim($rows)],
            'semicolon' => [strtr($rows, [',' => ';', 'Ade, Ltd' => 'Ade, Ltd'])],
            'tab' => [strtr($rows, [',' => "\t", 'Ade, Ltd' => 'Ade, Ltd'])],
            'sep= line' => ["sep=;\r\n".strtr($rows, [',' => ';', 'Ade, Ltd' => 'Ade, Ltd'])],
            'UTF-16, as Excel saves Unicode text' => ["\xFF\xFE".mb_convert_encoding(strtr($rows, [',' => "\t", 'Ade, Ltd' => 'Ade, Ltd']), 'UTF-16LE', 'UTF-8')],
            'line ends of an old Mac' => [str_replace(["\r\n", "\n"], "\r", $rows)],
        ];
    }

    #[DataProvider('csvFiles')]
    public function test_csv_files_of_every_kind(string $content): void
    {
        Sheetload::queue($this->text($content), ImportCustomers::class);
        $this->run1();

        $this->assertSame(['done', null, 3, 3], [$this->upload()->status, $this->upload()->failure, $this->upload()->rows_read, $this->upload()->rows_added]);
        $this->assertSame(['00123' => 'Ade, Ltd', '00124' => "said \"hi\"\nthere", 'C9' => '12" pipe'], DB::table('customers')->orderBy('id')->pluck('name', 'code')->all());
        $this->assertStringStartsWith('2025-12-09', DB::table('customers')->where('code', '00123')->value('joined'));
        $this->assertNull(DB::table('customers')->where('code', '00124')->value('balance'));
        $this->assertSame(5, $this->upload()->row, 'rows are counted as Excel shows them');
    }

    public function test_csv_text_that_is_not_unicode(): void
    {
        Sheetload::queue($this->text(mb_convert_encoding("customer code,name,balance,joined\nA,Café Zoë – €5,,", 'Windows-1252', 'UTF-8')), ImportCustomers::class);
        $this->run1();
        $this->assertSame('Café Zoë – €5', DB::table('customers')->value('name'));
    }

    public function test_a_quotation_mark_never_closed_does_not_swallow_the_rest_of_the_file(): void
    {
        foreach ([3, 60000] as $after) {
            Sheetload::queue($this->text("customer code,name,balance,joined\nA,One,,\nB,\"Two,,\n".str_repeat("C,some name to fill the line,,\n", $after)), ImportCustomers::class);
        }
        $this->run1();
        foreach ([1, 2] as $id) {
            $this->assertSame(['failed', 3], [$this->upload($id)->status, $this->upload($id)->failed_row]);
            $this->assertStringContainsString('never closed', $this->upload($id)->failure);
        }
        $this->assertSame([], $this->codes());
    }

    public function test_a_csv_file_goes_on_where_it_was_and_repeats_nothing(): void
    {
        config(['sheetload.block' => 2]);
        $csv = fn (string $name) => $this->text("customer code,name,balance,joined\nA,One,,\nB,Two,,\nC,$name,,\nD,Four,,\nA,Again,,\n", $name.'.csv');
        Sheetload::queue($csv(''), ImportCustomers::class);
        $this->run1();
        $this->assertSame([['A', 'B'], 'failed', 4], [$this->codes(), $this->upload()->status, $this->upload()->failed_row]);

        Storage::disk('local')->put($this->upload()->path, file_get_contents($csv('Three')));
        $this->upload()->retry();
        $this->run1();
        $this->assertSame([['A', 'B', 'C', 'D'], 'done', 4, 1], [$this->codes(), $this->upload()->status, $this->upload()->rows_added, $this->upload()->rows_repeated]);
    }

    public function test_old_excel_files(): void
    {
        if (! class_exists(Xls::class)) {
            $old = $this->text("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 600), 'old.xls');
            $this->expectExceptionMessage('Save the file as .xlsx');
            Sheetload::queue($old, ImportCustomers::class);
        }

        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([['Customer Code', 'Name', 'Balance', 'Joined'], [1001, 'Number as code', 1.25, 46000], [null], ['A', 'Text', '=1+2', null]]);
        $book->getActiveSheet()->setCellValueExplicit('A5', '00123', 's')->setCellValue('B5', 'Zeros');
        $book->createSheet()->setTitle('More')->fromArray([['Customer Code', 'Name', 'Balance', 'Joined'], ['B', 'Second sheet', null, null]]);
        (new Xls($book))->save($path = $this->text('', 'old.xls'));

        $this->assertStringEndsWith('.xls', Sheetload::queue($path, ImportCustomers::class)->path);
        $this->run1();
        $this->assertSame(['done', null, 4], [$this->upload()->status, $this->upload()->failure, $this->upload()->rows_added]);
        $this->assertSame(['00123', '1001', 'A', 'B'], $this->codes());
        $this->assertEquals(3, DB::table('customers')->where('code', 'A')->value('balance'), 'the result of a formula');
        $this->assertStringStartsWith('2025-12-09', DB::table('customers')->where('code', '1001')->value('joined'));

        file_put_contents($path, substr(file_get_contents($path), 0, 3000));
        Sheetload::queue($path, ImportCustomers::class);
        $this->run1();
        $this->assertStringContainsString('damaged', (string) $this->upload(2)->failure);
    }

    public function test_the_content_decides_what_a_file_is(): void
    {
        $xlsx = $this->sheet($this->customers(1, 2), 'really-new.xls');
        $this->assertStringEndsWith('.xlsx', Sheetload::queue($xlsx, ImportCustomers::class)->path);

        foreach ([['<table><tr><td>A</td></tr></table>', 'web-page.xls', 'whatever its name says'], ["\xD0\xCF\x11\xE0 locked", 'locked.xlsx', 'password'], ["a\0b", 'odd.csv', 'not a .csv'], ['', 'empty.csv', 'empty'], ['x', 'letter.docx', 'Only Excel']] as [$content, $name, $says]) {
            try {
                Sheetload::queue($this->text($content, $name), ImportCustomers::class);
                $this->fail($name);
            } catch (SheetloadException $e) {
                $this->assertStringContainsString($says, $e->getMessage());
            }
        }
    }

    public function test_dates(): void
    {
        $this->assertSame('2025-12-09 12:00:00', ExcelDate::parse(46000.5)->toDateTimeString());
        $this->assertSame('2026-02-28 00:00:00', ExcelDate::parse('28/02/2026', 'Y-m-d', 'd/m/Y')->toDateTimeString());
        $this->assertNull(ExcelDate::parse(''));
        $this->expectException(SheetloadException::class);
        ExcelDate::parse('31/02/2026', 'd/m/Y');
    }

    public function test_the_schedule_runs_it_every_minute(): void
    {
        $events = array_filter(app(Schedule::class)->events(), fn ($event) => str_contains((string) $event->command, 'sheetload:run'));
        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', reset($events)->expression);
    }

    private const HEADINGS = ['Customer Code', 'Name', 'Balance', 'Joined'];

    /** @return array<string, array{string, list<array>, string}> */
    public static function valuesWithoutHeading(): array
    {
        $file = fn (?string $heading, mixed $value) => [[...self::HEADINGS, $heading], ['A', 'One'], ['B', 'Two', null, null, $value], ['C', 'Three']];
        $none = 'Column E holds a value but has no heading.';
        $far = [['Customer Code', 'Name', 'Balance', 'Joined'], ['A', 'One'], ['B', 'Two', ...array_fill(0, 26, null), 'far']];

        return [
            '.xlsx' => ['xlsx', $file(null, 777), $none],
            '.csv' => ['csv', $file(null, 777), $none],
            'nought is a value' => ['xlsx', $file(null, 0), $none],
            'a heading of spaces' => ['xlsx', $file("\u{A0} ", 777), $none],
            'a heading of symbols, .xlsx' => ['xlsx', $file('#', 777), 'Column E holds a value but its heading "#" cannot be used'],
            'a heading of symbols, .csv' => ['csv', $file('%', 777), 'Column E holds a value but its heading "%" cannot be used'],
            'a heading in letters that give no name' => ['xlsx', $file('東京', 777), 'Column E holds a value but its heading "東京" cannot be used'],
            'nothing else in the row' => ['csv', [self::HEADINGS, ['A', 'One'], [null, null, null, null, 777]], $none],
            'an amount split by its own comma' => ['csv', [['Customer Code', 'Joined', 'Name', 'Balance'], ['A', null, 'One', '200'], ['B', null, 'Two', '1', '500']], $none],
            'past column Z' => ['csv', $far, 'Column AC holds a value but has no heading.'],
        ];
    }

    #[DataProvider('valuesWithoutHeading')]
    public function test_a_value_without_a_heading_stops_the_file_at_its_row(string $type, array $rows, string $says): void
    {
        Exceptions::fake();
        config(['sheetload.block' => 1]);
        Sheetload::queue($type === 'csv' ? $this->csv($rows) : $this->workbook(['S' => $rows]), ImportCustomers::class);
        $this->run1();

        $this->assertSame(['failed', 3], [$this->upload()->status, $this->upload()->failed_row]);
        $this->assertStringContainsString($says, $this->upload()->failure);
        $this->assertSame(['A'], $this->codes());
        Exceptions::assertNothingReported();
    }

    public function test_a_naira_sign_is_a_heading(): void
    {
        ImportCustomers::$onRow = function (array $row) {
            $this->assertSame(777, $row['n']);
        };
        Sheetload::queue($this->workbook(['S' => [[...self::HEADINGS, '₦'], ['A', 'One', null, null, 777]]]), ImportCustomers::class);
        $this->run1();
        $this->assertSame(['done', null], [$this->upload()->status, $this->upload()->failure]);
    }

    public function test_an_import_can_pass_over_values_without_a_heading(): void
    {
        ImportCustomers::$ignores = true;
        $rows = [[...self::HEADINGS, null, '#'], ['A', 'One', null, null, 777, 1]];
        Sheetload::queue($this->workbook(['S' => $rows]), ImportCustomers::class);
        Sheetload::queue($this->csv([...$rows, ['B', 'Two', null, null, 'note', 2]]), ImportCustomers::class);
        $this->run1();

        $this->assertSame([['done', null], ['done', null]], [[$this->upload()->status, $this->upload()->failure], [$this->upload(2)->status, $this->upload(2)->failure]]);
        $this->assertSame(['A', 'B'], $this->codes());
    }

    public function test_blank_columns_load_with_or_without_a_heading(): void
    {
        $rows = [[...self::HEADINGS, null, '#', ''], ['A', 'One', null, null, null, '', " \t\u{A0}"], [null, null, null, null, '  ', "\u{A0}"], ['B', 'Two', null, null, '  ']];
        Sheetload::queue($this->workbook(['S' => $rows]), ImportCustomers::class);
        Sheetload::queue($this->text("customer code,name,balance,joined,,,\nC,Three,,,,,\n,,,,,,\nD,Four,,, ,,\nE,Five,,,,,,,,,\n"), ImportCustomers::class);
        $this->run1();

        $this->assertSame(['done', null, 2], [$this->upload()->status, $this->upload()->failure, $this->upload()->rows_read]);
        $this->assertSame(['done', null, 3], [$this->upload(2)->status, $this->upload(2)->failure, $this->upload(2)->rows_read]);
        $this->assertSame(['A', 'B', 'C', 'D', 'E'], $this->codes());
    }

    public function test_an_import_knows_the_sheet_a_row_is_on(): void
    {
        Sheetload::queue($this->workbook(['One' => [self::HEADINGS, ['A', 'x'], ['B', 'x']], '2026' => [self::HEADINGS, ['C', 'x'], ['D', 'x']]]), ImportCustomers::class);
        $this->run1();
        $this->assertSame('done', $this->upload()->status);
        $this->assertSame([
            'map One A', 'rules One', 'map One B', 'rules One', 'save One 2,3',
            'map 2026 C', 'rules 2026', 'map 2026 D', 'rules 2026', 'save 2026 2,3',
        ], ImportCustomers::$seen);

        ImportCustomers::$seen = [];
        Sheetload::queue($this->csv([self::HEADINGS, ['E', 'x']]), ImportCustomers::class);
        $this->run1();
        $this->assertSame(['map  E', 'rules ', 'save  2'], ImportCustomers::$seen);
    }

    public function test_the_sheet_is_right_when_a_file_goes_on_in_a_later_one(): void
    {
        config(['sheetload.block' => 1]);
        $sheet = fn (string ...$codes) => [self::HEADINGS, ...array_map(fn (string $code) => [$code, 'x'], $codes)];
        Sheetload::queue($this->workbook(['One' => $sheet('A', 'B'), 'Two' => $sheet('C', 'D'), 'Three' => $sheet('E')]), ImportCustomers::class);

        ImportCustomers::$onRow = fn (array $row) => $row['customer_code'] === 'D' ? throw new Error('power cut') : null;
        $this->run1();
        $this->assertSame([1, 2], [$this->upload()->sheet, $this->upload()->row]);
        $this->upload()->update(['status' => 'loading']);      // as a crash leaves it

        ImportCustomers::$onRow = null;
        ImportCustomers::$seen = [];
        $this->run1();
        $this->assertSame(['done', 5], [$this->upload()->status, $this->upload()->rows_added]);
        $this->assertSame(['map Two D', 'rules Two', 'save Two 3', 'map Three E', 'rules Three', 'save Three 2'], ImportCustomers::$seen);
    }

    public function test_a_failure_names_the_sheet(): void
    {
        $good = [self::HEADINGS, ['A', 'One'], ['B', 'Two']];
        foreach ([
            [self::HEADINGS, ['C', 'Three'], ['D', null]],           // a rule
            [self::HEADINGS, ['C', 'x', null, null, 777]],      // a value without a heading
            [self::HEADINGS, ['C', 'x'], [null, 'no code']],         // found while saving
            [[null], ['C', 'x']],                                    // no headings at all
        ] as $bad) {
            Sheetload::queue($this->workbook(['One' => $good, 'Two' => $bad]), ImportCustomers::class);
        }
        Sheetload::queue($this->csv([self::HEADINGS, ['D', null]]), ImportCustomers::class);
        $this->run1();

        $this->assertSame([3, 2, 3, null, 2], array_map(fn (int $id) => $this->upload($id)->failed_row, range(1, 5)));
        $this->assertSame([
            'Sheet "Two": The name field is required.',
            'Sheet "Two": Column E holds a value but has no heading.',
            'Sheet "Two": "code" is empty, and it is what tells one record from another.',
            'Sheet "Two": Row 1 of the sheet holds no headings.',
            'The name field is required.',
        ], array_map(fn (int $id) => $this->upload($id)->failure, range(1, 5)));
        $this->assertSame(['failed Two', 'failed Two', 'failed Two', 'failed Two', 'failed '], array_values(preg_grep('/^failed/', ImportCustomers::$seen)));
    }
}
