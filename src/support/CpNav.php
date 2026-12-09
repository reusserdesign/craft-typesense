<?php

namespace reusser\search\support;

/**
 * The Site Search CP subnav, filtered by permission, plus redirects from pre-2.1 URLs.
 */
final class CpNav
{
    /**
     * @return array<string, array{label: string, url: string}>
     */
    public static function items(bool $canRules, bool $canManage, bool $analytics): array
    {
        $items = [];
        if ($canManage) {
            $items['overview'] = ['label' => 'Overview', 'url' => 'site-search'];
            if ($analytics) {
                $items['terms'] = ['label' => 'Search terms', 'url' => 'site-search/terms'];
            }
        }
        if ($canRules) {
            foreach (RuleTypes::TYPES as $type) {
                $slug = RuleTypes::slug($type);
                $items[$slug] = ['label' => RuleTypes::label($type), 'url' => "site-search/$slug"];
            }
            $items['test'] = ['label' => 'Test a search', 'url' => 'site-search/test'];
        }
        if ($canManage) {
            $items['indexes'] = ['label' => 'Indexes', 'url' => 'site-search/indexes'];
            $items['settings'] = ['label' => 'Settings', 'url' => 'site-search/settings'];
        }

        return $items;
    }

    public static function landing(bool $canRules, bool $canManage): string
    {
        return $canManage || !$canRules ? 'site-search' : 'site-search/' . RuleTypes::slug('pin');
    }

    /**
     * @param  string[]  $indexes  configured index handles
     */
    public static function legacyRedirect(string $path, array $indexes): ?string
    {
        if ($path === 'site-search/analytics') {
            return 'site-search/terms';
        }
        if ($path === 'site-search/rules') {
            return 'site-search/promoted';
        }
        if (!preg_match('#^site-search/(?:rules/)?([a-zA-Z][a-zA-Z0-9_]*)(?:/(synonym|pin|redirect)/(new|\d+))?$#', $path, $m)) {
            return null;
        }
        if (!in_array($m[1], $indexes, true)) {
            return null;
        }
        $type = $m[2] ?? 'pin';
        $rest = isset($m[3]) ? '/' . $m[3] : '';

        return 'site-search/' . RuleTypes::slug($type) . $rest . '?index=' . $m[1];
    }
}
