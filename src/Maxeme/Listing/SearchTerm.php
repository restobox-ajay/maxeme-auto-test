<?php

declare(strict_types=1);

namespace App\Maxeme\Listing;

use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * A sidebar search box's text (`find`), split into words: every word has to match somewhere, so
 * "vivian chang" finds VIVIAN CHANG whichever field holds each half.
 */
final class SearchTerm
{
    public const PARAM = 'find';

    /** Characters a phone number is typed with, dropped before comparing digits. */
    private const PHONE_PUNCTUATION = ['-', ' ', '(', ')', '.', '+'];

    /** @param list<string> $words lower-cased */
    private function __construct(
        public readonly string $text,
        public readonly array $words,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        return self::of((string) $request->query->get(self::PARAM, ''));
    }

    public static function of(string $text): self
    {
        $text = trim($text);
        $words = preg_split('/\s+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return new self($text, array_values(array_unique($words)));
    }

    public function isEmpty(): bool
    {
        return $this->words === [];
    }

    /**
     * An invoice number as typed ("00015836", "#15836", or with a document prefix such as
     * "INV-15836" / "WO-00015836"), or null when the text is not one.
     */
    public function invoiceNumber(): ?int
    {
        if (preg_match('~^[A-Za-z/-]*#?0*(\d+)$~', $this->text, $match) !== 1) {
            return null;
        }

        return (int) $match[1] > 0 ? (int) $match[1] : null;
    }

    /**
     * Narrows $query to rows where every word matches: a case-insensitive "contains" on any of
     * $columns, a digits-only "contains" on any of $phoneColumns (for a word with 3+ digits), or,
     * for a numeric word, whatever $number(QueryBuilder, param name) adds (e.g. an invoice number),
     * and for every word whatever $text(QueryBuilder, param name) adds, the param holding "%word%"
     * (e.g. a match in a related table).
     *
     * @param list<string> $columns
     * @param list<string> $phoneColumns
     * @param (callable(QueryBuilder, string): string)|null $number
     * @param (callable(QueryBuilder, string): string)|null $text
     */
    public function apply(QueryBuilder $query, array $columns, array $phoneColumns = [], ?callable $number = null, ?callable $text = null): void
    {
        foreach ($this->words as $i => $word) {
            $param = 'find_' . $i;
            $or = array_map(static fn (string $column): string => sprintf('LOWER(%s) LIKE :%s ESCAPE \'!\'', $column, $param), $columns);
            $query->setParameter($param, Like::contains($word));
            if ($text !== null) {
                $or[] = $text($query, $param);
            }

            $digits = preg_replace('/\D+/', '', $word) ?? '';
            if (strlen($digits) >= 3 && $phoneColumns !== []) {
                $query->setParameter($param . '_digits', '%' . $digits . '%');
                foreach ($phoneColumns as $column) {
                    $or[] = sprintf('%s LIKE :%s_digits ESCAPE \'!\'', self::stripped($column), $param);
                }
            }

            // An invoice number as shown ("inv-015842", "wo-00015836", "#15842") or bare ("15842").
            if ($number !== null && preg_match('~^(?:[a-z]{1,5}[-/]|#)?0*(\d+)$~', $word, $match) === 1 && (int) $match[1] > 0) {
                $query->setParameter($param . '_number', (int) $match[1]);
                $or[] = $number($query, $param . '_number');
            }

            $query->andWhere($query->expr()->orX(...$or));
        }
    }

    /** $column in DQL with the phone punctuation removed, to compare digits only. */
    public static function stripped(string $column): string
    {
        $sql = $column;
        foreach (self::PHONE_PUNCTUATION as $character) {
            $sql = sprintf("REPLACE(%s, '%s', '')", $sql, $character);
        }

        return $sql;
    }
}
