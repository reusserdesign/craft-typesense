<?php

namespace reusser\typesense\support;

use craft\base\ElementInterface;
use craft\base\FieldInterface;

/**
 * Pulls indexable text out of an element the same way Craft builds its own search index:
 * every field marked "searchable" in the field layout, nested Matrix entries included.
 */
final class ElementText
{
    /**
     * @param  string[]  $exclude  field handles to skip (e.g. ones you index separately)
     */
    public static function keywords(ElementInterface $element, array $exclude = [], int $maxLength = 30000): string
    {
        $layout = $element->getFieldLayout();
        if ($layout === null) {
            return '';
        }

        $parts = [];
        foreach ($layout->getCustomFields() as $field) {
            /** @var FieldInterface $field */
            if (!$field->searchable || in_array($field->handle, $exclude, true)) {
                continue;
            }

            $text = $field->getSearchKeywords($element->getFieldValue($field->handle), $element);
            if (trim($text) !== '') {
                $parts[] = $text;
            }
        }

        $text = preg_replace('/\s+/u', ' ', strip_tags(implode(' ', $parts))) ?? '';

        return mb_substr(trim($text), 0, $maxLength);
    }
}
