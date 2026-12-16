<?php

declare(strict_types=1);

namespace App\Maxeme\Listing;

use App\Maxeme\Validation\Param;
use Symfony\Component\HttpFoundation\Request;

/**
 * The server half of core's URL-driven admin tables: app.js turns a `.table-card`'s search box,
 * `th[data-sort-field]` headers, per-page select and pager into `q`, `sort`, `dir`, `page` and
 * `limit` query parameters, and its header filter row (`thead .filter-row [data-filter-field]`)
 * into `filters[field]`; this reads them back. The sort key is always one the list declared, so
 * it is safe to map onto a column; a filter field is only a key the list looks up in its own map.
 */
final class ListQuery
{
    /** app.js's PER_PAGE_OPTS: the per-page choices it draws in the table footer. */
    public const LIMITS = [20, 100, 200, 500];

    /** The highest page number read: with the largest limit it keeps the offset a plain int. */
    public const MAX_PAGE = 1_000_000_000;

    private function __construct(
        public readonly string $search,
        public readonly string $sort,
        public readonly string $dir,
        public readonly int $page,
        public readonly int $limit,
        public readonly string $defaultSort,
        public readonly string $defaultDir,
        /** @var array<string, string> the header filter row's non-blank values, field => text */
        public readonly array $filters = [],
    ) {
    }

    /** @param list<string> $sortKeys the first one is the default */
    public static function fromRequest(Request $request, array $sortKeys, string $defaultDir = 'asc'): self
    {
        // Param::string(): `?q[]=x` reads as blank here, where InputBag::get() answered it with a 400 (#822).
        $sort = Param::string($request->query, 'sort');
        $dir = strtolower(Param::string($request->query, 'dir', $defaultDir));
        $limit = self::intParam($request, 'limit', self::LIMITS[0]);
        $filters = [];
        $raw = $request->query->all()['filters'] ?? [];
        foreach (is_array($raw) ? $raw : [] as $field => $value) {
            if (is_string($field) && is_string($value) && trim($value) !== '') {
                $filters[$field] = trim($value);
            }
        }

        return new self(
            search: trim(Param::string($request->query, 'q')),
            sort: in_array($sort, $sortKeys, true) ? $sort : $sortKeys[0],
            dir: $dir === 'desc' ? 'desc' : 'asc',
            // Capped so (page - 1) * limit stays an int (?page=9223372036854775807 was a 500); ListPage then
            // clamps it to the last page once the row count is known (#822).
            page: min(self::MAX_PAGE, max(1, self::intParam($request, 'page', 1))),
            limit: in_array($limit, self::LIMITS, true) ? $limit : self::LIMITS[0],
            defaultSort: $sortKeys[0],
            defaultDir: $defaultDir,
            filters: $filters,
        );
    }

    /**
     * A whole-number query parameter, or $default when it is missing, blank or not a number.
     * InputBag::getInt() answers a blank value ("?page=", a form's empty select) with a
     * 400 Bad Request instead.
     */
    public static function intParam(Request $request, string $key, int $default = 0): int
    {
        $value = $request->query->all()[$key] ?? null;
        if (!is_scalar($value)) {
            return $default;
        }
        $int = filter_var(trim((string) $value), \FILTER_VALIDATE_INT);

        return $int === false ? $default : $int;
    }

    /** 'filter "x", name "y", sorted by name asc': the view, for the Activity Log line of an export. */
    public function describe(): string
    {
        return implode(', ', [
            ...($this->search !== '' ? [sprintf('filter "%s"', $this->search)] : []),
            ...array_map(static fn (string $field, string $text): string => sprintf('%s "%s"', $field, $text), array_keys($this->filters), $this->filters),
            sprintf('sorted by %s %s', $this->sort, $this->dir),
        ]);
    }

    /** The same view on another page (ListPage clamps to the last page with it). */
    public function withPage(int $page): self
    {
        $clone = clone $this;

        return new self($clone->search, $clone->sort, $clone->dir, max(1, $page), $clone->limit, $clone->defaultSort, $clone->defaultDir, $clone->filters);
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->limit;
    }
}
