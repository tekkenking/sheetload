<?php

return [

    // The database connection of the uploads table. Null is the application's default. The models you import into
    // must use the same one: rows and progress are saved in a single transaction.
    'connection' => env('SHEETLOAD_CONNECTION'),

    // Where uploaded files wait, and whether a file is deleted once it is loaded.
    'disk' => env('SHEETLOAD_DISK', 'local'),
    'folder' => 'sheetload',
    'delete_when_done' => false,

    // Adds "php artisan sheetload:run" to the schedule, every minute. The server's cron must run schedule:run.
    'schedule' => true,

    // Rows saved together, in one transaction.
    'block' => 1000,

    // PHP memory for one run. Null leaves PHP's own setting alone.
    'memory' => '512M',

    // A file whose run dies this many times without saving a single block is marked failed, so it cannot hold up
    // the files behind it.
    'attempts' => 3,

];
