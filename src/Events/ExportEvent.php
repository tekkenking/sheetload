<?php

namespace Tekkenking\Sheetload\Events;

use Illuminate\Queue\SerializesModels;
use Tekkenking\Sheetload\SheetDownload;

/** Something happened to an export. */
abstract class ExportEvent
{
    use SerializesModels;

    public function __construct(public SheetDownload $download)
    {
    }
}
