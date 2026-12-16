<?php

use Tekkenking\Sheetload\Number;

return [

    // The database connection of the uploads table. Null is the application's default. The models you import into
    // must use the same one: rows and progress are saved in a single transaction.
    'connection' => env('SHEETLOAD_CONNECTION'),

    // Where uploaded files wait, and whether a file is deleted once it is loaded.
    'disk' => env('SHEETLOAD_DISK', 'local'),
    'folder' => 'sheetload',
    'delete_when_done' => false,

    // The file of a failed upload is kept, so that it can be tried again. It holds people's data too: set a number of
    // days to have it deleted after that long without a change. Null keeps it.
    'keep_failed' => null,

    // The list of bad rows holds people's data: after this many days it is deleted. Null keeps it. No more than
    // "problems_listed" problems are written to one list, and a file with more is not loaded.
    'keep_problems' => 30,
    'problems_listed' => 50000,

    // Days until the file of an export is deleted. Null keeps it.
    'keep_exports' => 7,

    // The codes taken for money beside an amount, as in "NGN 1,500". Signs such as ₦ and $ always are. To add some:
    // [...Number::CURRENCIES, 'GHC']. To have a code that is also a word in your files refused, such as ALL or TOP, list
    // only those you use.
    'currencies' => Number::CURRENCIES,

    // Adds "php artisan sheetload:run" and "sheetload:export" to the schedule, every minute, and "sheetload:clean", every day. The server's cron must run schedule:run.
    'schedule' => true,

    // Rows saved together, in one transaction.
    'block' => 1000,

    // PHP memory for one run. Null leaves PHP's own setting alone.
    'memory' => '512M',

    // A file whose run dies this many times without saving a single block is marked failed, so it cannot hold up
    // the files behind it.
    'attempts' => 3,

];
