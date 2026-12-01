<?php

namespace reusser\typesense\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use DateTime;
use reusser\typesense\migrations\Install;
use reusser\typesense\support\RuleRows;

/**
 * Synonyms and pins editors manage in the CP, stored per index.
 */
class RuleStore extends Component
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(string $indexHandle, ?string $type = null): array
    {
        $rows = (new Query)
            ->from(Install::RULES)
            ->where(['indexHandle' => $indexHandle])
            ->andFilterWhere(['type' => $type])
            ->orderBy(['query' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        return array_map($this->_decode(...), $rows);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = (new Query)->from(Install::RULES)->where(['id' => $id])->one();

        return $row ? $this->_decode($row) : null;
    }

    /**
     * Config-shaped rules for IndexDefinition::rules().
     *
     * @return array{synonyms: array<int|string, string[]>, pins: array<string, array{pin: int[], hide: int[]}>}
     */
    public function config(string $indexHandle): array
    {
        return RuleRows::toConfig($this->all($indexHandle));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, string>  errors; empty when saved
     */
    public function save(array &$row): array
    {
        $errors = RuleRows::validate($row);
        if ($errors) {
            return $errors;
        }

        $now = Db::prepareDateForDb(new DateTime);
        $query = trim((string) preg_replace('/\s+/u', ' ', (string) ($row['query'] ?? '')));
        $data = [
            'indexHandle' => $row['indexHandle'],
            'type' => $row['type'],
            'query' => $query === '' ? null : mb_substr($query, 0, 100),
            'words' => array_values($row['words'] ?? []),
            'pinIds' => array_map('intval', array_values($row['pinIds'] ?? [])),
            'hideIds' => array_map('intval', array_values($row['hideIds'] ?? [])),
            'dateUpdated' => $now,
        ];

        if (!empty($row['id'])) {
            Db::update(Install::RULES, $data, ['id' => $row['id']]);
        } else {
            Db::insert(Install::RULES, $data + ['dateCreated' => $now, 'uid' => StringHelper::UUID()]);
            $row['id'] = (int) Craft::$app->getDb()->getLastInsertID();
        }

        return [];
    }

    public function delete(int $id): void
    {
        Db::delete(Install::RULES, ['id' => $id]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function _decode(array $row): array
    {
        foreach (['words', 'pinIds', 'hideIds'] as $key) {
            $value = is_string($row[$key]) ? Json::decode($row[$key]) : $row[$key];
            $row[$key] = is_array($value) ? $value : [];
        }
        $row['id'] = (int) $row['id'];

        return $row;
    }
}
