<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Infrastructure\Persistence;

/**
 * The LIKE pattern for "contains this typed term".
 *
 * A term typed by a loan officer is text, not a pattern: "100%" and "a_b" must
 * match those characters, not every row. The wildcards are escaped with '!',
 * and every statement that uses the pattern says `ESCAPE '!'` explicitly, so
 * the escape character does not depend on a driver's default (MySQL's is a
 * backslash, which PostgreSQL does not share).
 *
 * Lower-cased here and compared through LOWER() in SQL, so the match is
 * case-insensitive on every driver rather than depending on its collation.
 *
 * Duplicated verbatim in each akasente module rather than shared, for the same
 * reason as SqlDialect: a module may not import another module's internals.
 */
final class LikePattern
{
    public const string ESCAPE = '!';

    private function __construct()
    {
    }

    public static function contains(string $term): string
    {
        $escaped = str_replace(
            [self::ESCAPE, '%', '_'],
            [self::ESCAPE . self::ESCAPE, self::ESCAPE . '%', self::ESCAPE . '_'],
            mb_strtolower($term),
        );

        return '%' . $escaped . '%';
    }
}
