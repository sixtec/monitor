<?php

namespace Sixtec\Monitor\Events;

use Throwable;

/** An exception as data: class, masked message, frames (never the arguments) and what caused it. */
final class ExceptionData
{
    private const MAX_FRAMES = 40;

    /** @return array<string, mixed> */
    public static function from(Throwable $error): array
    {
        $previous = [];

        for ($cause = $error->getPrevious(); $cause !== null && count($previous) < 3; $cause = $cause->getPrevious()) {
            $previous[] = ['class' => $cause::class, 'message' => mb_substr(Masker::exception($cause), 0, 500)];
        }

        return [
            'class' => self::className($error::class),
            'message' => mb_substr(Masker::exception($error), 0, 2000),
            'code' => mb_substr((string) $error->getCode(), 0, 40),
            'file' => self::relative($error->getFile()),
            'line' => $error->getLine(),
            'frames' => self::frames($error),
            'previous' => $previous,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function frames(Throwable $error): array
    {
        $lines = max(0, min(10, (int) config('sixtec-monitor.errors.source_lines', 5)));
        $trace = $error->getTrace();
        $file = $error->getFile();
        $line = $error->getLine();
        $frames = [];
        $sources = 0;

        // Each trace entry says who called; the function it names is where the previous position is.
        foreach ([...$trace, []] as $entry) {
            $function = isset($entry['function']) ? (isset($entry['class']) ? self::className($entry['class']).($entry['type'] ?? '::') : '').$entry['function'] : null;
            $relative = self::relative($file);
            $app = $relative !== '[internal]' && ! str_starts_with($relative, 'vendor/') && ! str_starts_with($relative, '/') && $relative !== 'artisan' && $relative !== 'public/index.php';

            $frames[] = array_filter([
                'file' => $relative,
                'line' => $line,
                'function' => $function === null ? null : preg_replace('/\{closure[^}]*\}/', '{closure}', $function),
                'app' => $app,
                'source' => $app && $lines > 0 && $sources++ < 5 ? self::source($file, $line, $lines) : null,
            ], fn (mixed $value): bool => $value !== null);

            if (count($frames) >= self::MAX_FRAMES) {
                break;
            }

            $file = (string) ($entry['file'] ?? '');
            $line = (int) ($entry['line'] ?? 0);
        }

        return $frames;
    }

    /** @return array<int, string>|null */
    private static function source(string $file, int $line, int $around): ?array
    {
        if ($line < 1 || ! is_file($file) || ! is_readable($file) || filesize($file) > 2_000_000) {
            return null;
        }

        $all = file($file, FILE_IGNORE_NEW_LINES) ?: [];
        $source = [];

        for ($number = max(1, $line - $around); $number <= min(count($all), $line + $around); $number++) {
            $source[$number] = mb_substr(Masker::text($all[$number - 1]), 0, 200);
        }

        return $source;
    }

    private static function relative(string $file): string
    {
        if ($file === '') {
            return '[internal]';
        }

        $base = rtrim(base_path(), '/').'/';
        $real = rtrim((string) realpath(base_path()), '/').'/';

        // Releases behind a `current` symlink: the file may come with either path.
        foreach ([$base, $real] as $prefix) {
            if ($prefix !== '/' && str_starts_with($file, $prefix)) {
                return substr($file, strlen($prefix));
            }
        }

        return $file;
    }

    /** Anonymous classes carry the file path after a NUL byte. */
    private static function className(string $class): string
    {
        return strstr($class, "\0", true) ?: $class;
    }
}
