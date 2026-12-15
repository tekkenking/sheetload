<?php

namespace Tekkenking\Sheetload;

use Illuminate\Console\Command;

class CleanCommand extends Command
{
    protected $signature = 'sheetload:clean';

    protected $description = 'Delete lists of problems older than the days set in sheetload.keep_problems';

    public function handle(): int
    {
        if (! $days = (int) config('sheetload.keep_problems')) {
            return self::SUCCESS;
        }

        $old = SheetUpload::whereNotNull('problems')->whereIn('status', [SheetUpload::DONE, SheetUpload::FAILED])->where('updated_at', '<', now()->subDays($days));
        foreach ($old->lazyById() as $upload) {
            $upload->deleteProblems();
        }

        return self::SUCCESS;
    }
}
