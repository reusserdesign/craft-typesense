<?php

namespace reusser\typesense\services;

use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use DateTime;
use reusser\typesense\migrations\Install;
use reusser\typesense\support\ClickStats;
use reusser\typesense\support\QueryLog;

/**
 * What people search for, and which searches find nothing. Stores the query text only, nothing about the visitor.
 */
class Analytics extends Component
{
    public function log(string $indexHandle, int $siteId, ?string $query, int $found): void
    {
        $query = QueryLog::normalize($query);
        if ($query === null) {
            return;
        }

        Db::insert(Install::SEARCHES, [
            'indexHandle' => $indexHandle,
            'siteId' => $siteId,
            'query' => $query,
            'found' => max(0, $found),
            'dateCreated' => Db::prepareDateForDb(new DateTime),
        ]);
    }

    /**
     * @return array<int, array{indexHandle: string, query: string, searches: int, found: int, days: int}>
     */
    public function top(int $days = 30, int $limit = 25, bool $zeroOnly = false, ?string $indexHandle = null, ?int $siteId = null): array
    {
        $query = (new Query)
            ->select(['indexHandle', 'query', 'searches' => 'COUNT(*)', 'found' => 'MAX([[found]])', 'days' => 'COUNT(DISTINCT DATE([[dateCreated]]))'])
            ->from(Install::SEARCHES)
            ->where(['>=', 'dateCreated', Db::prepareDateForDb(new DateTime("-$days days"))])
            ->andFilterWhere(['indexHandle' => $indexHandle, 'siteId' => $siteId])
            ->groupBy(['indexHandle', 'query'])
            ->orderBy(['searches' => SORT_DESC, 'query' => SORT_ASC])
            ->limit($limit);

        if ($zeroOnly) {
            $query->having(['MAX([[found]])' => 0]);
        }

        return array_map(fn (array $row) => [
            'indexHandle' => (string) $row['indexHandle'],
            'query' => (string) $row['query'],
            'searches' => (int) $row['searches'],
            'found' => (int) $row['found'],
            'days' => (int) $row['days'],
        ], $query->all());
    }

    public function logClick(string $indexHandle, int $siteId, ?string $query, int $elementId, int $position): void
    {
        $query = QueryLog::normalize($query);
        if ($query === null || $elementId < 1 || $position < 1) {
            return;
        }

        Db::insert(Install::CLICKS, [
            'indexHandle' => $indexHandle,
            'siteId' => $siteId,
            'query' => $query,
            'elementId' => $elementId,
            'position' => min($position, 32767),
            'dateCreated' => Db::prepareDateForDb(new DateTime),
        ]);
    }

    /**
     * Most searched queries with click-through rate and average clicked position.
     *
     * @return array<int, array{indexHandle: string, query: string, searches: int, found: int, clicks: int, ctr: float, position: float|null}>
     */
    public function withClicks(int $days = 30, int $limit = 200): array
    {
        $clicks = (new Query)
            ->select(['indexHandle', 'query', 'clicks' => 'COUNT(*)', 'position' => 'AVG([[position]])'])
            ->from(Install::CLICKS)
            ->where(['>=', 'dateCreated', Db::prepareDateForDb(new DateTime("-$days days"))])
            ->groupBy(['indexHandle', 'query'])
            ->all();

        return ClickStats::merge($this->top($days, $limit), array_map(fn (array $row) => [
            'indexHandle' => (string) $row['indexHandle'],
            'query' => (string) $row['query'],
            'clicks' => (int) $row['clicks'],
            'position' => (float) $row['position'],
        ], $clicks));
    }

    public function prune(int $days): void
    {
        $before = Db::prepareDateForDb(new DateTime("-$days days"));
        Db::delete(Install::SEARCHES, ['<', 'dateCreated', $before]);
        Db::delete(Install::CLICKS, ['<', 'dateCreated', $before]);
    }
}
