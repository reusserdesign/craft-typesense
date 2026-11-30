<?php

namespace reusser\typesense\variables;

use reusser\typesense\models\SearchResult;
use reusser\typesense\Plugin;

/**
 * craft.typesense
 */
class TypesenseVariable
{
    /**
     * {% set results = craft.typesense.search('content', keywords, {perPage: 20, page: craft.app.request.pageNum}) %}
     *
     * @param  array<string, mixed>  $options
     */
    public function search(string $index, ?string $query, array $options = []): SearchResult
    {
        return Plugin::getInstance()->search->search($index, $query, $options);
    }
}
