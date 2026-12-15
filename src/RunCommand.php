<?php

namespace Tekkenking\Sheetload;

use Illuminate\Console\Command;

class RunCommand extends Command
{
    protected $signature = 'sheetload:run';

    protected $description = 'Load the Excel files that wait, one after another';

    public function handle(Loader $loader): int
    {
        if ($memory = config('sheetload.memory')) {
            ini_set('memory_limit', $memory);
        }

        $ran = (new OneRun((new SheetUpload())->getConnection()))->attempt(function () use ($loader) {
            // a file still marked "loading" was cut short: nobody else can be at it
            while ($upload = SheetUpload::whereIn('status', [SheetUpload::LOADING, SheetUpload::WAITING])->orderBy('id')->first()) {
                $this->line('loading '.$upload->name);
                $loader->load($upload);
                $upload->refresh();
                $this->line($upload->name.': '.$upload->status.', '.$upload->rows_added.' added, '.$upload->rows_repeated.' repeated'
                    .($upload->failure ? ' ('.$upload->failure.')' : ''));

                if ($upload->status === SheetUpload::LOADING) {
                    break;      // another run took it over
                }
            }
        });

        if (! $ran) {
            $this->line('another run is loading: nothing to do');
        }

        return self::SUCCESS;
    }
}
