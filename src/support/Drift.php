<?php

namespace reusser\typesense\support;

/**
 * Difference between the documents Craft says belong in an index and the ones Typesense has.
 */
final class Drift
{
    /**
     * @param  string[]  $missing  document ids Craft expects that the index lacks
     * @param  string[]  $stale  document ids in the index that no longer belong
     */
    private function __construct(
        public readonly array $missing,
        public readonly array $stale,
    ) {
    }

    /**
     * @param  string[]  $expected
     * @param  string[]  $indexed
     */
    public static function compare(array $expected, array $indexed): self
    {
        $expected = array_flip($expected);
        $indexed = array_flip($indexed);

        return new self(
            array_map('strval', array_keys(array_diff_key($expected, $indexed))),
            array_map('strval', array_keys(array_diff_key($indexed, $expected))),
        );
    }

    public function inSync(): bool
    {
        return $this->missing === [] && $this->stale === [];
    }

    /**
     * Element ids behind the drifted documents, so each is re-synced once (across all its sites).
     *
     * @return int[]
     */
    public function elementIds(): array
    {
        $ids = [];
        foreach ([...$this->missing, ...$this->stale] as $docId) {
            if (preg_match('/^(\d+)-\d+$/', $docId, $m)) {
                $ids[(int) $m[1]] = true;
            }
        }

        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    /**
     * @return string[]
     */
    public function sample(int $limit = 10): array
    {
        return array_slice([...$this->missing, ...$this->stale], 0, $limit);
    }
}
