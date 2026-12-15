<?php

namespace Tekkenking\Sheetload\Tests;

use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    /** @var callable|null */
    public static $onCode = null;

    protected $casts = ['joined' => 'date:Y-m-d'];

    public function setCodeAttribute(mixed $code): void
    {
        if (self::$onCode) {
            (self::$onCode)($code);
        }
        $this->attributes['code'] = $code;
    }
}
