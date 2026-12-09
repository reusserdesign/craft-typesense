<?php

namespace reusser\search\engines;

/**
 * Features that differ between engines. Unsupported ones are skipped, not errors.
 */
final class Capabilities
{
    public function __construct(
        /** Pinned and hidden results for exact queries. */
        public readonly bool $pins = true,
        /** Hybrid keyword + embedding search from the index's `semantic` config. */
        public readonly bool $semantic = true,
        /** Per-field weights from `ranking.weights`; without them, queryBy order decides. */
        public readonly bool $fieldWeights = true,
        /** The `sort` option. */
        public readonly bool $sort = true,
    ) {}
}
