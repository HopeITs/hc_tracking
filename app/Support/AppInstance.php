<?php

declare(strict_types=1);

namespace App\Support;

use WeakMap;

/**
 * A number for the running application instance that is never reused.
 *
 * In-memory lookups key themselves on the application so a new instance (a
 * new request in a long-lived worker, a new test) reads fresh data.
 * `spl_object_id(app())` is not safe for that: PHP hands a freed object's id
 * to the next object, so a new application could inherit the last one's
 * lookups. A WeakMap entry dies with its application instead.
 */
final class AppInstance
{
    /** @var WeakMap<object, int>|null */
    private static ?WeakMap $ids = null;

    private static int $next = 0;

    public static function id(): int
    {
        self::$ids ??= new WeakMap;
        $app = app();

        return self::$ids[$app] ??= ++self::$next;
    }
}
