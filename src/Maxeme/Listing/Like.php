<?php

declare(strict_types=1);

namespace App\Maxeme\Listing;

/**
 * QA 679: typed search text in a LIKE is literal. "%" and "_" are SQL wildcards, so a search for "%"
 * listed every client and "john_smith" matched "johnXsmith". Every LIKE on typed text carries
 * ESCAPE '!' and its parameter is built with contains() / escape().
 */
final class Like
{
    public const ESCAPE_CHAR = '!';

    /** "%text%" with the text's own %, _ and ! escaped. */
    public static function contains(string $text): string
    {
        return '%' . self::escape($text) . '%';
    }

    public static function escape(string $text): string
    {
        return strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }
}
