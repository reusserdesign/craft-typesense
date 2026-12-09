<?php

namespace reusser\search\support;

/**
 * One index's health row for the CP: document counts, drift, and an overall state.
 */
final class IndexStatus
{
    /**
     * @return array{handle: string, alias: string, collection: string|null, docs: int|null, eligible: int, missing: int|null, stale: int|null, sample: string[], state: 'ok'|'drift'|'missing'}
     */
    public static function row(string $handle, string $alias, ?string $collection, ?int $docs, int $eligible, ?Drift $drift): array
    {
        return [
            'handle' => $handle,
            'alias' => $alias,
            'collection' => $collection,
            'docs' => $collection ? $docs : null,
            'eligible' => $eligible,
            'missing' => $drift ? count($drift->missing) : null,
            'stale' => $drift ? count($drift->stale) : null,
            'sample' => $drift?->sample() ?? [],
            'state' => match (true) {
                $collection === null => 'missing',
                $drift !== null && !$drift->inSync() => 'drift',
                default => 'ok',
            },
        ];
    }
}
