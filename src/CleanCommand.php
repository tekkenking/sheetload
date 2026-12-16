<?php

namespace Tekkenking\Sheetload;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class CleanCommand extends Command
{
    protected $signature = 'sheetload:clean';

    protected $description = 'Delete old exports, old lists of problems and the files of old failed uploads, as set in the keep_ settings of sheetload';

    public function handle(): int
    {
        if ($days = (int) config('sheetload.keep_failed')) {
            foreach (SheetUpload::where('status', SheetUpload::FAILED)->where('updated_at', '<', now()->subDays($days))->lazyById() as $upload) {
                if ($upload->refresh()->status === SheetUpload::FAILED && $upload->fileExists()) {      // not tried again just now
                    Storage::disk($upload->disk)->delete($upload->path);
                }
            }
        }

        if ($days = (int) config('sheetload.keep_problems')) {
            $old = SheetUpload::whereNotNull('problems')->whereIn('status', [SheetUpload::DONE, SheetUpload::FAILED])->where('updated_at', '<', now()->subDays($days));
            foreach ($old->lazyById() as $upload) {
                $upload->deleteProblems();
            }
        }

        if ($days = (int) config('sheetload.keep_exports')) {
            foreach (SheetDownload::whereNotNull('path')->where('finished_at', '<', now()->subDays($days))->lazyById() as $download) {
                $download->deleteFile();
            }
        }

        return self::SUCCESS;
    }
}
