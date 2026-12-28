<?php

declare(strict_types=1);

namespace DbSimply\Sql;

/**
 * Tells what kind of statement a piece of SQL is, without parsing it.
 *
 * It reads the statement's top-level words: the bare words outside string
 * literals, quoted identifiers, comments and parentheses. That is enough to
 * answer the two questions the console asks -- does this only read, and
 * does it throw data away -- and it errs on the careful side: anything it
 * cannot place is treated as a write.
 *
 * This is a guard against mistakes, not a security boundary. What a session
 * can do is decided by the database user's privileges; a read-only session
 * is also held to read-only transactions on the server.
 */
final class Analyzer
{
    private const array READ_KEYWORDS = ['SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'HELP', 'TABLE', 'VALUES', 'CHECKSUM', 'USE'];

    private const array WRITE_KEYWORDS = ['INSERT', 'UPDATE', 'DELETE', 'REPLACE'];

    /**
     * What a common table expression may be instead of a SELECT, on
     * PostgreSQL: a statement that changes rows and hands them on.
     */
    private const array CTE_WRITE_KEYWORDS = [...self::WRITE_KEYWORDS, 'MERGE'];

    /**
     * @return array{keyword: string, readOnly: bool, destructive: ?string}
     */
    public static function analyze(string $sql): array
    {
        [$words, $executableComment, $everyWord] = self::words($sql);
        $keyword = self::mainKeyword($words);

        return [
            'keyword' => $keyword,
            'readOnly' => ! $executableComment && self::isReadOnly($keyword, $words) && ! self::writesInWith($everyWord),
            'destructive' => self::destructive($keyword, $words),
        ];
    }

    /**
     * Whether a statement is a PostgreSQL COPY to or from the client: COPY …
     * FROM STDIN or COPY … TO STDOUT. The rows of one travel on the
     * connection itself, which only a client written for it can feed or
     * read. A COPY to or from a file on the server is not one of these.
     */
    public static function copiesThroughClient(string $sql): bool
    {
        // Nearly every statement is told apart without reading its words.
        if (stripos($sql, 'COPY') === false) {
            return false;
        }

        [$words] = self::words($sql);

        return ($words[0] ?? '') === 'COPY' && array_intersect(['STDIN', 'STDOUT'], $words) !== [];
    }

    /**
     * The statement's verb. A WITH clause is looked past, to the statement
     * its common table expressions feed.
     *
     * @param  list<string>  $words
     */
    private static function mainKeyword(array $words): string
    {
        $first = $words[0] ?? '';

        if ($first !== 'WITH') {
            return $first;
        }

        foreach (array_slice($words, 1) as $word) {
            if (in_array($word, ['SELECT', 'TABLE', 'VALUES', ...self::WRITE_KEYWORDS], true)) {
                return $word;
            }
        }

        return $first;
    }

    /**
     * @param  list<string>  $words
     */
    private static function isReadOnly(string $keyword, array $words): bool
    {
        // ANALYZE runs the statement it analyses: ANALYZE SELECT reads,
        // ANALYZE UPDATE writes, and ANALYZE TABLE rewrites statistics.
        if ($keyword === 'ANALYZE') {
            return ($words[1] ?? '') === 'SELECT';
        }

        if (! in_array($keyword, self::READ_KEYWORDS, true)) {
            return false;
        }

        // SELECT … INTO writes a file or variables.
        if (in_array('INTO', $words, true)) {
            return false;
        }

        // EXPLAIN ANALYZE runs what it explains.
        if (in_array($keyword, ['EXPLAIN', 'DESCRIBE', 'DESC'], true) && in_array('ANALYZE', $words, true)) {
            return array_intersect(self::WRITE_KEYWORDS, $words) === [];
        }

        return true;
    }

    /**
     * Whether a WITH clause anywhere in the statement may hold one that
     * changes rows: WITH gone AS (DELETE … RETURNING *) SELECT … reads like
     * a SELECT and deletes. The words are not placed, only found, so a
     * WITH query that locks rows FOR UPDATE counts as well.
     *
     * @param  list<string>  $everyWord
     */
    private static function writesInWith(array $everyWord): bool
    {
        return in_array('WITH', $everyWord, true) && array_intersect(self::CTE_WRITE_KEYWORDS, $everyWord) !== [];
    }

    /**
     * Why a statement destroys data, or null when it does not.
     *
     * @param  list<string>  $words
     */
    private static function destructive(string $keyword, array $words): ?string
    {
        return match (true) {
            $keyword === 'DROP' => 'drops '.self::object($words[1] ?? '', $words),
            $keyword === 'TRUNCATE' => 'empties a table',
            $keyword === 'DELETE' && ! in_array('WHERE', $words, true) => 'deletes every row of a table',
            $keyword === 'UPDATE' && ! in_array('WHERE', $words, true) => 'changes every row of a table',
            $keyword === 'ALTER' && in_array('DROP', $words, true) => 'drops part of a table',
            default => null,
        };
    }

    /**
     * @param  list<string>  $words
     */
    private static function object(string $word, array $words): string
    {
        $word = in_array($word, ['TEMPORARY', 'OR'], true) ? ($words[2] ?? '') : $word;

        return match ($word) {
            'DATABASE', 'SCHEMA' => 'a database',
            'TABLE', 'TABLES' => 'a table',
            'VIEW' => 'a view',
            'INDEX' => 'an index',
            'PROCEDURE' => 'a procedure',
            'FUNCTION' => 'a function',
            'TRIGGER' => 'a trigger',
            'EVENT' => 'an event',
            'USER' => 'a user',
            default => 'something',
        };
    }

    /**
     * The upper-cased bare words at the top level of the statement, whether
     * it holds an executable comment, and the bare words at every depth,
     * those inside parentheses included.
     *
     * @return array{0: list<string>, 1: bool, 2: list<string>}
     */
    public static function words(string $sql): array
    {
        $words = [];
        $everyWord = [];
        $depth = 0;
        $executableComment = false;
        $inExecutableComment = false;
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];

            if ($char === "'" || $char === '"' || $char === '`') {
                $i = self::skipQuoted($sql, $i, $char);

                continue;
            }

            if ($char === '#' || ($char === '-' && ($sql[$i + 1] ?? '') === '-' && ord($sql[$i + 2] ?? ' ') <= 32)) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end + 1;

                continue;
            }

            if ($char === '/' && ($sql[$i + 1] ?? '') === '*') {
                // An executable comment's content is SQL: read on into it,
                // past its version number.
                if (($sql[$i + 2] ?? '') === '!' || substr($sql, $i + 2, 2) === 'M!') {
                    $executableComment = true;
                    $inExecutableComment = true;
                    $i += ($sql[$i + 2] === '!') ? 3 : 4;
                    $i += strspn($sql, '0123456789', $i);

                    continue;
                }

                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;

                continue;
            }

            if ($inExecutableComment && $char === '*' && ($sql[$i + 1] ?? '') === '/') {
                $inExecutableComment = false;
                $i += 2;

                continue;
            }

            if ($char === '(') {
                $depth++;
                $i++;

                continue;
            }

            if ($char === ')') {
                $depth = max(0, $depth - 1);
                $i++;

                continue;
            }

            $run = strspn($sql, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_$', $i);

            if ($run > 0) {
                $word = strtoupper(substr($sql, $i, $run));

                // Numbers are not words.
                if (! ctype_digit($word)) {
                    $everyWord[] = $word;

                    if ($depth === 0) {
                        $words[] = $word;
                    }
                }

                $i += $run;

                continue;
            }

            $i++;
        }

        return [$words, $executableComment, $everyWord];
    }

    private static function skipQuoted(string $sql, int $i, string $quote): int
    {
        $length = strlen($sql);
        $i++;

        while ($i < $length) {
            $char = $sql[$i];

            if ($char === '\\' && $quote !== '`') {
                $i += 2;

                continue;
            }

            if ($char === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i += 2;

                    continue;
                }

                return $i + 1;
            }

            $i++;
        }

        return $length;
    }
}
