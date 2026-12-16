<?php

namespace Tekkenking\Sheetload\Tests;

use RuntimeException;

class ImportThatFailsToTell extends ImportCustomers
{
    public function done(): void
    {
        throw new RuntimeException('the mail server is down');
    }

    public function failed(): void
    {
        throw new RuntimeException('the mail server is down');
    }
}
