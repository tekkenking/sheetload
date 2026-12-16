<?php

namespace Tekkenking\Sheetload;

use Closure;
use Throwable;

/** Lets the application know. Its listeners and hooks may fail: that goes to the log and never touches the file. */
class Tell
{
    public static function event(object $event): void
    {
        self::safely(fn () => event($event));
    }

    public static function safely(Closure $hook): void
    {
        try {
            $hook();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
