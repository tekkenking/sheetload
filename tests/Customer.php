<?php

namespace Tekkenking\Sheetload\Tests;

use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    protected $casts = ['joined' => 'date:Y-m-d'];
}
