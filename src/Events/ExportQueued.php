<?php

namespace Tekkenking\Sheetload\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** An export was put in line, for the first time or again. */
class ExportQueued extends ExportEvent implements ShouldDispatchAfterCommit
{
}
