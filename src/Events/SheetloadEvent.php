<?php

namespace Tekkenking\Sheetload\Events;

use Illuminate\Queue\SerializesModels;
use Tekkenking\Sheetload\SheetUpload;

/** Something happened to an uploaded file. */
abstract class SheetloadEvent
{
    use SerializesModels;

    public function __construct(public SheetUpload $upload)
    {
    }
}
