<?php

namespace Sixtec\Monitor\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * What the app tells the Sixtec monitor from its own code.
 *
 * @method static void check(string $key, string $label, \Closure $callback)
 * @method static void increment(string $name, int $by = 1, array<string, string|int|bool> $tags = [])
 * @method static void gauge(string $name, int|float $value, array<string, string|int|bool> $tags = [])
 * @method static void timing(string $name, float $milliseconds, array<string, string|int|bool> $tags = [])
 * @method static mixed measure(string $name, \Closure $callback, array<string, string|int|bool> $tags = [])
 * @method static void context(\Closure $callback)
 * @method static void beforeSend(\Closure $callback)
 * @method static void captureException(\Throwable $error)
 *
 * @see \Sixtec\Monitor\Monitor
 */
class Monitor extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Sixtec\Monitor\Monitor::class;
    }
}
