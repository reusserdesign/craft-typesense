<?php

namespace reusser\typesense\models;

use Closure;
use Twig\Markup;

/**
 * Typesense response wrapped for Twig: hydrated elements in relevance order,
 * highlights, facet counts and paging data.
 */
class SearchResult
{
    public readonly int $total;

    public readonly int $totalPages;

    public readonly int $first;

    public readonly int $last;

    public readonly ?string $error;

    /** @var array<string, mixed>[] */
    public readonly array $hits;

    /** @var array<int, array<string, mixed>> elementId => highlight map */
    private array $_highlights = [];

    /** @var array<int, object>|null */
    private ?array $_elements = null;

    /**
     * @param  array<string, mixed>  $response
     * @param  Closure(int[]): array<int, object>  $loader  returns elements keyed by id
     */
    public function __construct(
        public readonly array $response,
        public readonly int $page,
        public readonly int $perPage,
        private readonly Closure $loader,
    ) {
        $this->hits = $response['hits'] ?? [];
        $this->error = $response['error'] ?? null;
        $this->total = (int) ($response['found'] ?? 0);
        $this->totalPages = $perPage > 0 ? (int) ceil($this->total / $perPage) : 0;
        $this->first = $this->hits === [] ? 0 : ($page - 1) * $perPage + 1;
        $this->last = $this->hits === [] ? 0 : $this->first + count($this->hits) - 1;

        foreach ($this->hits as $hit) {
            $id = (int) ($hit['document']['elementId'] ?? 0);
            $map = [];
            foreach ($hit['highlight'] ?? [] as $field => $h) {
                $map[$field] = $h['snippet'] ?? $h['value'] ?? null;
            }
            $this->_highlights[$id] = $map;
        }
    }

    /**
     * Element ids in relevance order. Feed into a Craft query with .id(ids).fixedOrder().
     *
     * @return int[]
     */
    public function getIds(): array
    {
        return array_map(fn (array $hit) => (int) $hit['document']['elementId'], $this->hits);
    }

    /**
     * @return object[]
     */
    public function getElements(): array
    {
        if ($this->_elements !== null) {
            return $this->_elements;
        }

        $ids = $this->getIds();
        $found = $ids === [] ? [] : ($this->loader)($ids);

        $this->_elements = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $this->_elements[] = $found[$id];
            }
        }

        return $this->_elements;
    }

    public function hasNextPage(): bool
    {
        return $this->page < $this->totalPages;
    }

    public function highlight(int $elementId, string $field): ?string
    {
        return $this->_highlights[$elementId][$field] ?? null;
    }

    /**
     * Highlight safe to output as HTML: everything escaped, then only bare <mark>/</mark> restored.
     * Indexed text is plain text and may contain "<" from decoded entities, so never output highlight() raw.
     */
    public function safeHighlight(int $elementId, string $field): ?Markup
    {
        $snippet = $this->highlight($elementId, $field);
        if ($snippet === null) {
            return null;
        }

        $escaped = htmlspecialchars($snippet, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = str_replace(['&lt;mark&gt;', '&lt;/mark&gt;'], ['<mark>', '</mark>'], $escaped);

        return new Markup($html, 'UTF-8');
    }

    /**
     * @return array<string, int>
     */
    public function facet(string $field): array
    {
        foreach ($this->response['facet_counts'] ?? [] as $facet) {
            if ($facet['field_name'] === $field) {
                return array_column($facet['counts'], 'count', 'value');
            }
        }

        return [];
    }
}
