<?php

declare(strict_types=1);

namespace DbSimply\Sql;

/**
 * Splits SQLite text into statements, the way the sqlite3 shell does.
 *
 * A semicolon only ends a statement outside string literals ('…', with ''
 * for a quote), quoted identifiers ("…", `…`, […]) and comments (-- … and
 * /* … *\/). A trigger is the one statement with semicolons of its own: its
 * body is statements, each ended by one, and the trigger ends at the END
 * that follows the last of them -- which is how SQLite itself tells
 * (sqlite3_complete).
 */
final class SqliteSplitter
{
    /**
     * @return list<Statement>
     */
    public static function split(string $sql): array
    {
        $statements = [];
        $length = strlen($sql);
        $position = 0;
        $start = 0;
        $segment = 0;
        $line = 1;
        $startLine = null;
        // Where the statement's own text starts, past any comment before it.
        $first = 0;

        $emit = static function (int $end, int $next) use ($sql, &$statements, &$start, &$segment, &$startLine, &$line): void {
            $text = trim(substr($sql, $start, $end - $start));

            if ($startLine !== null && $text !== '') {
                $statements[] = new Statement($text, $startLine, $next, $line, ';');
            }

            $start = $next;
            $segment = $next;
            $startLine = null;
        };

        while ($position < $length) {
            $char = $sql[$position];
            $next = $sql[$position + 1] ?? '';

            if ($char === "\n") {
                $line++;
                $position++;

                continue;
            }

            if (ctype_space($char)) {
                $position++;

                continue;
            }

            if ($char === '-' && $next === '-') {
                $end = strpos($sql, "\n", $position);
                $position = $end === false ? $length : $end;

                continue;
            }

            if ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $position + 2);
                $end = $end === false ? $length : $end + 2;
                $line += substr_count($sql, "\n", $position, $end - $position);
                $position = $end;

                continue;
            }

            if ($startLine === null) {
                $startLine = $line;
                $first = $position;
            }

            if ($char === ';') {
                // Inside a trigger, only the semicolon after its END ends it.
                if (self::isTrigger(substr($sql, $first, $position - $first))
                    && strtoupper(trim(substr($sql, $segment, $position - $segment))) !== 'END') {
                    $segment = $position + 1;
                    $position++;

                    continue;
                }

                $emit($position, $position + 1);
                $position++;

                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`' || $char === '[') {
                $position = self::skipQuoted($sql, $position, $char === '[' ? ']' : $char, $line);

                continue;
            }

            $position++;
        }

        $emit($length, $length);

        return $statements;
    }

    private static function isTrigger(string $text): bool
    {
        return preg_match('/^CREATE\s+(?:TEMP\s+|TEMPORARY\s+)?TRIGGER\b/i', $text) === 1;
    }

    /**
     * Skip a quoted string or identifier, returning the offset after it. A
     * doubled quote is a quote, except in brackets, which have no escape.
     */
    private static function skipQuoted(string $sql, int $position, string $close, int &$line): int
    {
        $length = strlen($sql);
        $position++;

        while ($position < $length) {
            $char = $sql[$position];

            if ($char === "\n") {
                $line++;
            }

            if ($char === $close) {
                if ($close !== ']' && ($sql[$position + 1] ?? '') === $close) {
                    $position += 2;

                    continue;
                }

                return $position + 1;
            }

            $position++;
        }

        return $length;
    }
}
