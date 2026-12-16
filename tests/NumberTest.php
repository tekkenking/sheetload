<?php

namespace Tekkenking\Sheetload\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use PHPUnit\Framework\Attributes\DataProvider;
use Tekkenking\Sheetload\Number;
use Tekkenking\Sheetload\OnBadRow;
use Tekkenking\Sheetload\Sheetload;
use Tekkenking\Sheetload\SheetloadException;

class NumberTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function amounts(): array
    {
        $all = [
            '1,500' => '1500', '1,234,567.89' => '1234567.89', ' 1,500.00 ' => '1500.00', '-1,500' => '-1500', '(1,500.50)' => '-1500.50', '₦1,500' => '1500',
            '-₦1,500' => '-1500', '₦-1,500' => '-1500', '(₦1,500)' => '-1500', '$ 12.50' => '12.50', 'NGN 1,500' => '1500', '1,500 NGN' => '1500', "1\u{A0}500" => '1500', '1,50,000' => '150000',
        ];

        return array_combine(array_keys($all), array_map(fn ($text, $number) => [(string) $text, $number], array_keys($all), $all));
    }

    #[DataProvider('amounts')]
    public function test_an_amount_is_cleaned_where_the_table_wants_a_number(string $text, string $number): void
    {
        ImportCustomers::$rules = [];
        foreach ([OnBadRow::Stop, OnBadRow::Refuse] as $i => $mode) {
            ImportCustomers::$onBad = $mode;
            Sheetload::queue($this->sheet([['A'.$i, '1,500', $text]]), ImportCustomers::class);
            $this->run1();
            $this->assertNull($this->upload($i + 1)->failure);
            $row = DB::table('customers')->where('code', 'A'.$i)->first();
            $this->assertEquals((float) $number, $row->balance);
            $this->assertSame('1,500', $row->name, 'a text column is left as it is');
        }
        $this->assertSame((float) $number, (float) Number::parse($text));
    }

    public function test_a_rule_that_wants_a_number_is_enough(): void
    {
        foreach (['numeric|min:1000', ['required', 'integer'], [Rule::numeric()->min(1000)], 'decimal:0,2'] as $i => $rule) {
            ImportCustomers::$rules = ['name' => $rule];      // a text column
            Sheetload::queue($this->sheet([['A'.$i, '₦1,500', null]]), ImportCustomers::class);
            $this->run1();
            $this->assertSame([null, '1500'], [$this->upload($i + 1)->failure, DB::table('customers')->where('code', 'A'.$i)->value('name')]);
        }

        ImportCustomers::$rules = ['name' => 'digits:4'];
        Sheetload::queue($this->sheet([['B', '1,500', null]]), ImportCustomers::class);
        $this->run1();
        $this->assertStringContainsString('must be 4 digits', $this->upload(5)->failure, 'a code, not an amount');
    }

    public function test_what_could_mean_two_things_is_not_guessed(): void
    {
        ImportCustomers::$onBad = OnBadRow::Refuse;
        ImportCustomers::$rules = ['balance' => 'nullable|numeric'];
        $unclear = ['1,50', '1.500,00', '1,5000', '12,5OO', 'N/A', '15%', '(5', '(-5)', '1,500 000'];
        Sheetload::queue($this->sheet(array_map(fn (int $i, string $text) => ['A'.$i, 'x', $text], array_keys($unclear), $unclear)), ImportCustomers::class);
        $this->run1();
        $this->assertSame(count($unclear), $this->upload()->rows_bad);

        foreach ($unclear as $text) {
            try {
                Number::parse($text);
                $this->fail($text);
            } catch (SheetloadException $e) {
                $this->assertSame('"'.$text.'" is not clearly a number.', $e->getMessage());
            }
        }
    }

    public function test_a_strict_import_takes_only_plain_numbers(): void
    {
        ImportCustomers::$strict = true;
        ImportCustomers::$rules = [];      // the table alone says that a balance is a number
        config(['sheetload.block' => 1]);
        Sheetload::queue($this->sheet([['A', '1,500', '1500.50'], ['B', 'x', -5], ['C', 'x', null], ['D', 'x', '1,500'], ['E', 'x', 1]]), ImportCustomers::class);
        $this->run1();
        $this->assertSame(['failed', 5, 'Sheet "Sheet1": "1,500" is not a plain number.', ['A', 'B', 'C']], [$this->upload()->status, $this->upload()->failed_row, $this->upload()->failure, $this->codes()]);

        ImportCustomers::$onBad = OnBadRow::Skip;
        Sheetload::queue($this->sheet([['F', 'x', '₦5'], ['G', 'x', 'N/A'], ['H', 'x', '5']]), ImportCustomers::class);
        $this->run1();
        $this->assertSame(['done', 2, 1], [$this->upload(2)->status, $this->upload(2)->rows_bad, $this->upload(2)->rows_added]);
        $this->assertStringContainsString('Sheet1,2,balance,₦5,"""₦5"" is not a plain number."', Storage::disk('local')->get($this->upload(2)->problems));
    }

    public function test_a_strict_export_stops_at_what_it_would_clean(): void
    {
        ExportCustomers::reset();
        DB::table('customers')->insert(['code' => 'A', 'name' => '1,500']);
        ExportCustomers::$headings = ['Amount'];
        ExportCustomers::$numbers = ['Amount'];
        ExportCustomers::$map = fn ($customer) => [$customer->name];
        foreach ([[false, 'done', null], [true, 'failed', '"1,500" under "Amount" is not a plain number.']] as [$strict, $status, $failure]) {
            ExportCustomers::$strict = $strict;
            $download = Sheetload::export(ExportCustomers::class, 'x.xlsx');
            Artisan::call('sheetload:export');
            $this->assertSame([$status, $failure], [$download->refresh()->status, $download->failure]);
        }
        DB::table('customers')->update(['name' => '1500.00']);
        $download->retry();
        Artisan::call('sheetload:export');
        $this->assertSame('done', $download->refresh()->status);
    }

    public function test_parse_for_use_in_map(): void
    {
        $this->assertSame([1500, 1500.5, 1500, 2.5, 7, null, null, null], array_map(Number::parse(...), ['1,500', '₦1,500.50', '1500', 2.5, 7, null, '', '  ']));
        $this->assertSame('1234567890123456.78', Number::parse('1,234,567,890,123,456.78'), 'no digit is lost: PHP keeps 15');
    }
}
