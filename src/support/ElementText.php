<?php

namespace reusser\typesense\support;

use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\fields\BaseRelationField;

/**
 * Pulls indexable text out of an element the same way Craft builds its own search index:
 * every field marked "searchable" in the field layout, nested Matrix entries included.
 *
 * Relation fields (tags, categories, related entries) are skipped by default: they contribute other
 * elements' titles, which reads as noise in snippets. Index them as their own fields instead.
 */
final class ElementText
{
    /** Field classes that never hold readable body text. */
    public const SKIPPED_FIELD_TYPES = [
        BaseRelationField::class,
        'nystudio107\\seomatic\\fields\\SeoSettings',
    ];

    /**
     * @param  string[]  $exclude  field handles to skip (e.g. ones you index separately)
     */
    public static function keywords(ElementInterface $element, array $exclude = [], int $maxLength = 30000, bool $includeRelations = false): string
    {
        $layout = $element->getFieldLayout();
        if ($layout === null) {
            return '';
        }

        $parts = [];
        foreach ($layout->getCustomFields() as $field) {
            /** @var FieldInterface $field */
            if (!$field->searchable || in_array($field->handle, $exclude, true) || self::_isSkipped($field, $includeRelations)) {
                continue;
            }

            $text = $field->getSearchKeywords($element->getFieldValue($field->handle), $element);
            if (trim($text) !== '') {
                $parts[] = $text;
            }
        }

        $text = self::clean(implode(' ', $parts));

        return mb_substr(trim($text), 0, $maxLength);
    }

    /**
     * HTML → plain text. Block-level tags become spaces so "creation.</p><p>Light" doesn't index as one word.
     */
    public static function clean(string $html): string
    {
        $html = preg_replace('/<(br|\/?(p|div|li|h[1-6]|tr|td|th|blockquote|figure|figcaption|section|article))\b[^>]*>/i', ' ', $html) ?? '';
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private static function _isSkipped(FieldInterface $field, bool $includeRelations): bool
    {
        foreach (self::SKIPPED_FIELD_TYPES as $type) {
            if ($type === BaseRelationField::class && $includeRelations) {
                continue;
            }
            if (is_a($field, $type)) {
                return true;
            }
        }

        return false;
    }
}
