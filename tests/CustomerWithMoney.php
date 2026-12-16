<?php

namespace Tekkenking\Sheetload\Tests;

class CustomerWithMoney extends Customer
{
    protected $table = 'customers';

    /** @var array<string, string> */
    public static array $more = [];

    protected function casts(): array
    {
        return self::$more;
    }
}
