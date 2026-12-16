<?php

namespace Tekkenking\Sheetload\Events;

use Tekkenking\Sheetload\SheetUpload;

/** A block of rows was saved. The totals are on $upload. */
class BlockSaved extends SheetloadEvent
{
    public function __construct(SheetUpload $upload, public int $read, public int $added, public int $repeated)
    {
        parent::__construct($upload);
    }
}
