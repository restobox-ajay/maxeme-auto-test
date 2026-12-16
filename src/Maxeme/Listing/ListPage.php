<?php

declare(strict_types=1);

namespace App\Maxeme\Listing;

use App\Doctrine\CaseInsensitiveSort;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;

/**
 * One page of a server-side list, plus what the list template needs for its sort headers,
 * search box and footer (see templates/maxeme/_macros.html.twig).
 *
 * @template T
 */
final class ListPage
{
    /** @param list<T> $items */
    private function __construct(
        public readonly array $items,
        public readonly int $total,
        public readonly ListQuery $query,
    ) {
    }

    /**
     * One page of a list already searched, filtered and sorted in PHP (a list built from two sources,
     * e.g. the merged Reminders page).
     *
     * @template U
     *
     * @param list<U> $all
     *
     * @return self<U>
     */
    public static function fromArray(array $all, ListQuery $query): self
    {
        $query = self::clamped($query, count($all));

        return new self(array_slice($all, $query->offset(), $query->limit), count($all), $query);
    }

    /**
     * Applies the list's search box, column search boxes, sort and page to $queryBuilder (see filter()).
     *
     * @param array<string, string> $sorts sort key => DQL column (the keys ListQuery was built with)
     * @param list<string> $searchColumns DQL columns the search box looks in
     * @param array<string, string> $filterColumns column search box field => DQL column
     * @param (callable(QueryBuilder, string): ?string)|null $searchAlso see filter()
     *
     * @return self<mixed>
     */
    public static function paginate(QueryBuilder $queryBuilder, ListQuery $query, array $sorts, array $searchColumns, array $filterColumns = [], ?callable $searchAlso = null): self
    {
        self::filter($queryBuilder, $query, $sorts, $searchColumns, $filterColumns, $searchAlso)
            ->setFirstResult($query->offset())
            ->setMaxResults($query->limit);

        $paginator = new Paginator($queryBuilder, fetchJoinCollection: false);
        $total = count($paginator);
        // #822: a page past the end is the last page (it used to be an empty one that read "Showing 19981 to 19753").
        $clamped = self::clamped($query, $total);
        if ($clamped->page !== $query->page) {
            $queryBuilder->setFirstResult($clamped->offset());
            $paginator = new Paginator($queryBuilder, fetchJoinCollection: false);
        }

        return new self(iterator_to_array($paginator, false), $total, $clamped);
    }

    /** $query on a page that exists: 1 to the last page of $total rows. */
    private static function clamped(ListQuery $query, int $total): ListQuery
    {
        $last = max(1, (int) ceil($total / $query->limit));

        return $query->page > $last ? $query->withPage($last) : $query;
    }

    /**
     * Applies the list's search box (a case-insensitive "contains" across $searchColumns), its
     * column search boxes (a case-insensitive "contains" on each filled box's column in
     * $filterColumns; every one has to match) and its sort (then the root alias's id, for a stable
     * order) to $queryBuilder, but no page: every row of the current view, e.g. for an export.
     * A text column sorts case-insensitively ("abc" next to "ABC", as the mockup's tables sort);
     * numbers and dates sort as they are. $searchAlso(QueryBuilder, search text) may add one more
     * condition the search box can match (e.g. an invoice number), or return null.
     *
     * @param array<string, string> $sorts
     * @param list<string> $searchColumns
     * @param array<string, string> $filterColumns
     * @param (callable(QueryBuilder, string): ?string)|null $searchAlso
     */
    public static function filter(QueryBuilder $queryBuilder, ListQuery $query, array $sorts, array $searchColumns, array $filterColumns = [], ?callable $searchAlso = null): QueryBuilder
    {
        foreach (array_intersect_key($query->filters, $filterColumns) as $field => $text) {
            $queryBuilder
                ->andWhere(sprintf('LOWER(%s) LIKE :list_filter_%s ESCAPE \'!\'', $filterColumns[$field], $field))
                ->setParameter('list_filter_' . $field, Like::contains(mb_strtolower($text)));
        }

        if ($query->search !== '' && $searchColumns !== []) {
            $or = array_map(static fn (string $column): string => sprintf('LOWER(%s) LIKE :list_search ESCAPE \'!\'', $column), $searchColumns);
            $extra = $searchAlso !== null ? $searchAlso($queryBuilder, $query->search) : null;
            if ($extra !== null) {
                $or[] = $extra;
            }
            $queryBuilder
                ->andWhere($queryBuilder->expr()->orX(...$or))
                ->setParameter('list_search', Like::contains(mb_strtolower($query->search)));
        }

        $alias = $queryBuilder->getRootAliases()[0];

        return $queryBuilder
            ->orderBy(CaseInsensitiveSort::expression($queryBuilder, $sorts[$query->sort]), $query->dir)
            ->addOrderBy($alias . '.id', 'ASC');
    }

    public function pageCount(): int
    {
        return max(1, (int) ceil($this->total / $this->query->limit));
    }
}
