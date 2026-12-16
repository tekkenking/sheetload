<?php

namespace Tekkenking\Sheetload\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Orchestra\Testbench\TestCase as Testbench;
use RuntimeException;
use Tekkenking\Sheetload\OnBadRow;
use Tekkenking\Sheetload\OnDuplicate;
use Tekkenking\Sheetload\SheetloadServiceProvider;
use Tekkenking\Sheetload\SheetUpload;
use ZipArchive;

/**
 * Runs on SQLite in memory. For another database: SHEETLOAD_TEST_DB=<a database whose name ends in _test>, with
 * SHEETLOAD_TEST_DRIVER (mysql, mariadb or pgsql; mysql when left out), _HOST, _PORT, _USER and _PASSWORD.
 * Its tables are dropped and made again.
 */
abstract class TestCase extends Testbench
{
    protected const HEADINGS = ['Customer Code', 'Name', 'Balance', 'Joined'];

    private array $files = [];

    protected function getPackageProviders($app): array
    {
        return [SheetloadServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $database = getenv('SHEETLOAD_TEST_DB');
        $driver = getenv('SHEETLOAD_TEST_DRIVER') ?: 'mysql';
        if ($database && ! str_ends_with($database, '_test')) {
            throw new RuntimeException('The test database name must end in "_test".');
        }

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $database ? [
            'driver' => $driver, 'host' => getenv('SHEETLOAD_TEST_HOST') ?: '127.0.0.1', 'port' => getenv('SHEETLOAD_TEST_PORT') ?: 3306,
            'database' => $database, 'username' => getenv('SHEETLOAD_TEST_USER'), 'password' => getenv('SHEETLOAD_TEST_PASSWORD'),
            'prefix' => '', 'strict' => true,
        ] + ($driver === 'pgsql' ? ['charset' => 'utf8'] : ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']) : ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        $this->artisan('migrate')->run();
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->decimal('balance', 12, 2)->nullable();
            $table->date('joined')->nullable();
            $table->timestamps();
            $table->unique('code');
        });
        Storage::fake('local');

        ImportCustomers::$duplicate = OnDuplicate::Skip;
        ImportCustomers::$unique = ['code'];
        ImportCustomers::$onRow = null;
        ImportCustomers::$ignores = false;
        ImportCustomers::$seen = [];
        ImportCustomers::$onBad = OnBadRow::Stop;
        ImportCustomers::$limit = null;
        ImportCustomers::$required = [];
        ImportCustomers::$repeatedHeadings = false;
        ImportCustomers::$conflicts = false;
        ImportCustomers::$strict = false;
        Customer::$onCode = null;
        ImportCustomers::$rules = ['name' => 'required'];
        ImportCustomers::$check = null;
    }

    protected function tearDown(): void
    {
        array_map(fn (string $file) => @unlink($file), $this->files);
        array_map(fn ($connection) => $connection->disconnect(), DB::getConnections());      // PostgreSQL takes 100 at most
        parent::tearDown();
    }

    protected function run1(): string
    {
        Artisan::call('sheetload:run');

        return Artisan::output();
    }

    protected function codes(): array
    {
        return DB::table('customers')->orderBy('code')->pluck('code')->all();
    }

    /** @return list<array> code, name, balance, joined */
    protected function customers(int $from, int $to): array
    {
        return array_map(fn (int $n) => [sprintf('C%05d', $n), 'Customer '.$n, $n + 0.5, 46000], range($from, $to));
    }

    /** Writes a workbook; a null cell is left out, as Excel does. @param array<string, list<array>> $sheets name => rows */
    protected function workbook(array $sheets, string $name = 'customers.xlsx', bool $shared = true): string
    {
        $dir = sys_get_temp_dir().'/sheetload-'.uniqid();
        mkdir($dir);
        $this->files[] = $path = $dir.'/'.$name;

        $texts = [];
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $list = $relations = '';
        $i = 0;
        foreach ($sheets as $title => $rows) {
            $i++;
            $xml = '';
            foreach (array_values($rows) as $r => $row) {
                $xml .= '<row r="'.($r + 1).'">';
                foreach (array_values($row) as $c => $value) {
                    $at = chr(65 + $c).($r + 1);
                    if ($value instanceof Formula) {
                        $xml .= '<c r="'.$at.'"'.$value->xml.'</c>';
                    } elseif (is_string($value) && $shared) {
                        $xml .= '<c r="'.$at.'" t="s"><v>'.($texts[$value] ??= count($texts)).'</v></c>';
                    } elseif (is_string($value)) {
                        $xml .= '<c r="'.$at.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
                    } elseif ($value !== null) {
                        $xml .= '<c r="'.$at.'"><v>'.$value.'</v></c>';
                    }
                }
                $xml .= '</row>';
            }
            $zip->addFromString("xl/worksheets/sheet$i.xml", '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$xml.'</sheetData></worksheet>');
            $list .= '<sheet name="'.$title.'" sheetId="'.$i.'" r:id="rId'.$i.'"/>';
            $relations .= '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
        }
        $strings = implode('', array_map(fn ($text) => '<si><t xml:space="preserve">'.htmlspecialchars((string) $text, ENT_XML1).'</t></si>', array_keys($texts)));
        $zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$strings.'</sst>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$list.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relations
            .'<Relationship Id="rIdS" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->close();

        return $path;
    }

    protected function text(string $content, string $name = 'customers.csv'): string
    {
        $dir = sys_get_temp_dir().'/sheetload-'.uniqid();
        mkdir($dir);
        file_put_contents($this->files[] = $dir.'/'.$name, $content);

        return $dir.'/'.$name;
    }

    /** @param list<array> $rows */
    protected function csv(array $rows): string
    {
        return $this->text(implode("\n", array_map(fn (array $row) => implode(',', $row), $rows)));
    }

    /** @param list<array> $rows */
    protected function sheet(array $rows, string $name = 'customers.xlsx'): string
    {
        return $this->workbook(['Sheet1' => [['Customer Code', 'Name', 'Balance', 'Joined'], ...$rows]], $name);
    }

    protected function upload(int $id = 1): SheetUpload
    {
        return SheetUpload::findOrFail($id);
    }
}
