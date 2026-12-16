<?php

namespace Tekkenking\Sheetload;

use Illuminate\Console\Command;

class ExportCommand extends Command
{
    protected $signature = 'sheetload:export';

    protected $description = 'Write the exports that wait, one after another';

    public function handle(Exporter $exporter): int
    {
        if ($memory = config('sheetload.memory')) {
            ini_set('memory_limit', $memory);
        }

        $ran = (new OneRun((new SheetDownload())->getConnection(), 'export'))->attempt(function () use ($exporter) {
            // one still marked "writing" was cut short: nobody else can be at it
            while ($download = SheetDownload::whereIn('status', [SheetDownload::WRITING, SheetDownload::WAITING])->orderBy('id')->first()) {
                $this->line('writing '.$download->name);
                $exporter->export($download);
                $download->refresh();
                $this->line($download->name.': '.$download->status.', '.$download->rows_written.' rows'.($download->failure ? ' ('.$download->failure.')' : ''));

                if ($download->status === SheetDownload::WRITING) {
                    break;      // another run took it over
                }
            }
        });

        if (! $ran) {
            $this->line('another run is writing: nothing to do');
        }

        return self::SUCCESS;
    }
}
