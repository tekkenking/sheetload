<?php

namespace Tekkenking\Sheetload\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** A file was put in line, for the first time or again. */
class FileQueued extends SheetloadEvent implements ShouldDispatchAfterCommit
{
}
