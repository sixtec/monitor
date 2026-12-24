<?php

namespace Sixtec\Monitor\Events;

use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * Takes personal data and secrets out of what leaves the server. It works on
 * patterns (e-mail, CPF, CNPJ, long numbers, tokens, sensitive keys): a name
 * written in a free-text log message cannot be recognised, so apps should not
 * write one there.
 */
final class Masker
{
    private const SECRET_KEYS = 'password|passwd|senha|secret|segredo|token|authorization|cookie|api_?key|appid|access_?key|private_?key|credential|cpf|cnpj|rg|pis|cvv|card';

    public static function text(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        $masked = preg_replace([
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
            '/\b\d{2}\.?\d{3}\.?\d{3}\/\d{4}-?\d{2}\b/',
            '/\b\d{3}\.\d{3}\.\d{3}-?\d{2}\b/',
            '/\bBearer\s+\S+/i',
            '/\b((?:'.self::SECRET_KEYS.')["\']?\s*[=:]\s*["\']?)[^\s"\'&,;}]+/i',
            '/\b(?:sk|pk|smk|sxs|ghp|xox[abp])[-_][A-Za-z0-9_\-]{12,}/',
            // CPF, CNPJ, phone, card and document numbers without punctuation.
            '/(?<![\w.])\d{9,}(?![\w.])/',
        ], ['[email]', '[cnpj]', '[cpf]', 'Bearer [filtered]', '$1[filtered]', '[key]', '[number]'], $text);

        return $masked ?? '[unreadable]';
    }

    /** SQL with its placeholders; literals written inside the statement are masked too. */
    public static function sql(string $sql): string
    {
        $sql = preg_replace(["/'(?:[^'\\\\]|\\\\.|'')*'/s", '/\b\d{5,}\b/', '/\s+/'], ["'?'", '?', ' '], mb_scrub($sql, 'UTF-8'));

        // `in (?, ?, ?, …)` of any length is the same query.
        return trim((string) preg_replace('/\(\s*\?(?:\s*,\s*\?)+\s*\)/', '(?…)', (string) $sql));
    }

    /** A path without the query string and with token-like segments replaced. */
    public static function path(string $path): string
    {
        return (string) preg_replace('#/(?=[A-Za-z0-9_\-]*\d)[A-Za-z0-9_\-]{20,}(?=/|$)#', '/{token}', self::text(strtok($path, '?#') ?: '/'));
    }

    /**
     * The message of an exception. Database errors carry the values being
     * saved, the host and the user: only the driver's message (literals
     * masked) and the statement with its placeholders go.
     */
    public static function exception(Throwable $error): string
    {
        if ($error instanceof QueryException) {
            return self::quoted($error->getPrevious()?->getMessage() ?? 'Database error').' (SQL: '.self::sql($error->getSql()).')';
        }

        return $error instanceof PDOException ? self::quoted($error->getMessage()) : self::text($error->getMessage());
    }

    /**
     * Log context: sensitive keys filtered, objects reduced to their class,
     * depth and size limited.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function context(array $data, int $depth = 0): array
    {
        $clean = [];

        foreach (array_slice($data, 0, 30, true) as $key => $value) {
            $clean[$key] = match (true) {
                is_string($key) && preg_match('/(?:^|_|-)(?:'.self::SECRET_KEYS.')(?:$|_|-)|password|senha|token|secret/i', $key) === 1 => '[filtered]',
                $value instanceof Throwable => $value::class.': '.mb_substr(self::exception($value), 0, 300),
                is_array($value) => $depth >= 2 ? '[…]' : self::context($value, $depth + 1),
                is_string($value) => mb_substr(self::text($value), 0, 500),
                is_int($value) => abs($value) >= 100_000_000 ? '[number]' : $value,
                is_bool($value), is_float($value), $value === null => $value,
                is_object($value) => '['.$value::class.']',
                default => '['.get_debug_type($value).']',
            };
        }

        return $clean;
    }

    private static function quoted(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        // Unknown table or column: what is quoted is the schema, not data.
        if (preg_match('/^SQLSTATE\[42S(?:02|22)\]/', $text) === 1) {
            return self::text($text);
        }

        // Elsewhere only the names after "key" and "column" are kept. The whole
        // literal is consumed either way, so the quotes never lose their pairs.
        return self::text((string) preg_replace_callback(
            "/(\\b(?:key|column) )?'((?:[^'\\\\]|\\\\.)*)'/",
            fn (array $match): string => $match[1] !== '' && preg_match('/^[A-Za-z_][\w.\-]{0,63}$/', $match[2]) === 1 ? $match[0] : $match[1]."'?'",
            $text,
        ));
    }
}
