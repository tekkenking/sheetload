<?php

/*
 * Loads and writes one file with Sheetload and with Laravel Excel. See benchmark.md.
 *
 *   php benchmark.php make 50000
 *   php benchmark.php sheetload 50000
 *   php benchmark.php excel 50000 10000      (the last number: rows in a chunk)
 *   php benchmark.php export-sheetload 50000
 *   php benchmark.php export-excel 50000
 */

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithBatchInserts;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithUpserts;
use Maatwebsite\Excel\Concerns\WithValidation;
use Maatwebsite\Excel\ExcelServiceProvider;
use Maatwebsite\Excel\Facades\Excel;
use Orchestra\Testbench\Foundation\Application;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tekkenking\Sheetload\ExcelDate;
use Tekkenking\Sheetload\Sheetload;
use Tekkenking\Sheetload\SheetExport;
use Tekkenking\Sheetload\SheetImport;
use Tekkenking\Sheetload\SheetloadServiceProvider;

require __DIR__.'/vendor/autoload.php';

ini_set('memory_limit', '-1');
[, $do, $rows] = $argv;
$file = __DIR__."/payments-$rows.xlsx";

const RULES = ['reference' => 'required|max:20', 'amount' => 'required|numeric|min:1'];

class Payment extends Model
{
    protected $guarded = [];

    protected $casts = ['paid_on' => 'date:Y-m-d'];
}

class WithSheetload extends SheetImport
{
    public function model(): string
    {
        return Payment::class;
    }

    public function uniqueBy(): array
    {
        return ['reference'];
    }

    public function rules(): array
    {
        return RULES;
    }

    public function map(array $row): ?array
    {
        return ['paid_on' => ExcelDate::parse($row['paid_on'])] + $row;
    }
}

class WithLaravelExcel implements Import, ToModel, WithBatchInserts, WithChunkReading, WithHeadingRow, WithUpserts, WithValidation
{
    public function __construct(private int $chunk)
    {
    }

    public function model(array $row): Model|array|null
    {
        return new Payment(['paid_on' => Date::excelToDateTimeObject($row['paid_on'])] + $row);
    }

    public function rules(): array
    {
        return RULES;
    }

    public function uniqueBy(): string|array
    {
        return 'reference';
    }

    public function batchSize(): int
    {
        return 1000;
    }

    public function chunkSize(): int
    {
        return $this->chunk;
    }
}

const HEADINGS = ['Reference', 'Member Number', 'Amount', 'Paid On', 'Method'];

class ExportWithSheetload extends SheetExport
{
    public function query(): Builder
    {
        return Payment::query();
    }

    public function headings(): array
    {
        return HEADINGS;
    }

    public function map(Model $payment): ?array
    {
        return [$payment->reference, $payment->member_number, (float) $payment->amount, $payment->paid_on, $payment->method];
    }
}

class ExportWithLaravelExcel implements Export, FromQuery, WithColumnFormatting, WithHeadings, WithMapping
{
    public function query(): Builder
    {
        return Payment::query();
    }

    public function headings(): array
    {
        return HEADINGS;
    }

    public function map(mixed $payment): array
    {
        return [$payment->reference, $payment->member_number, (float) $payment->amount, Date::dateTimeToExcel($payment->paid_on), $payment->method];
    }

    public function columnFormats(): array
    {
        return ['D' => 'yyyy-mm-dd'];
    }
}

if ($do === 'make') {
    $book = new Spreadsheet();
    $sheet = $book->getActiveSheet()->fromArray([['Reference', 'Member Number', 'Amount', 'Paid On', 'Method']]);
    for ($i = 1; $i <= $rows; $i++) {
        $sheet->fromArray([[sprintf('PAY-%07d', $i), sprintf('SAV-%05d', $i % 20000), $i / 4 + 1, 45000 + $i % 900, $i % 2 ? 'cash' : 'transfer']], null, 'A'.($i + 1));
    }
    (new Xlsx($book))->save($file);
    exit;
}

Application::create(options: ['extra' => ['providers' => [SheetloadServiceProvider::class, ExcelServiceProvider::class]]]);
@unlink($database = __DIR__.'/benchmark.sqlite');
touch($database);
config([
    'database.default' => 'benchmark', 'database.connections.benchmark' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => ''],
    'filesystems.disks.local' => ['driver' => 'local', 'root' => __DIR__.'/files'],
]);
foreach (glob(__DIR__.'/vendor/tekkenking/sheetload/database/migrations/*.php') as $migration) {
    (require $migration)->up();
}
Schema::create('payments', function ($table) {
    $table->id();
    $table->string('reference')->unique();
    $table->string('member_number');
    $table->decimal('amount', 12, 2);
    $table->date('paid_on');
    $table->string('method');
    $table->timestamps();
});

if (str_starts_with($do, 'export')) {
    foreach (array_chunk(range(1, $rows), 1000) as $numbers) {
        DB::table('payments')->insert(array_map(fn (int $i) => [
            'reference' => sprintf('PAY-%07d', $i), 'member_number' => sprintf('SAV-%05d', $i % 20000), 'amount' => $i / 4 + 1,
            'paid_on' => '2025-12-09', 'method' => $i % 2 ? 'cash' : 'transfer',
        ], $numbers));
    }
}

$start = microtime(true);
match ($do) {
    'sheetload' => Sheetload::queue($file, WithSheetload::class, again: true) && Artisan::call('sheetload:run'),
    'excel' => Excel::import(new WithLaravelExcel((int) ($argv[3] ?? 1000)), $file),
    'export-sheetload' => Sheetload::export(ExportWithSheetload::class, 'payments.xlsx') && Artisan::call('sheetload:export'),
    'export-excel' => Excel::store(new ExportWithLaravelExcel(), 'payments.xlsx', 'local'),
};
printf("%s: %.0f s, %d rows in the table, sum %s\n", $do, microtime(true) - $start, DB::table('payments')->count(), DB::table('payments')->sum('amount'));
foreach (Storage::allFiles('sheetload/exports') ?: array_filter(Storage::files(), fn ($name) => $name === 'payments.xlsx') as $written) {
    printf("%s: %.1f MB\n", $written, Storage::size($written) / 1e6);
    Storage::delete($written);
}
