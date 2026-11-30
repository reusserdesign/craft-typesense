<?php

namespace reusser\typesense\support;

/**
 * Script-based language guessing. Cheap and reliable for non-Latin scripts; Latin-script languages
 * (English, Spanish, …) can't be told apart this way, so they return null and need an explicit field.
 */
final class Language
{
    /** One CJK character carries roughly as much text as this many Latin letters. */
    private const DENSE_WEIGHT = 2.5;

    private const DENSE = ['ko', 'ja', 'zh'];

    /** Order matters: kana before Han, since Japanese mixes both. */
    private const SCRIPTS = [
        'ko' => '\p{Hangul}',
        'ja' => '\p{Hiragana}\p{Katakana}',
        'zh' => '\p{Han}',
        'ru' => '\p{Cyrillic}',
        'ar' => '\p{Arabic}',
        'he' => '\p{Hebrew}',
        'th' => '\p{Thai}',
        'el' => '\p{Greek}',
    ];

    /**
     * Language of the dominant non-Latin script, or null when the text is mostly Latin.
     *
     * @param  float  $threshold  share of letters that must be in the script
     */
    public static function detectScript(string $text, float $threshold = 0.3): ?string
    {
        $letters = preg_match_all('/\p{L}/u', $text);
        if (!$letters) {
            return null;
        }

        $dense = preg_match_all('/[\p{Hangul}\p{Hiragana}\p{Katakana}\p{Han}]/u', $text);
        $weightedTotal = ($letters - $dense) + $dense * self::DENSE_WEIGHT;

        foreach (self::SCRIPTS as $language => $class) {
            $count = preg_match_all("/[$class]/u", $text);
            $weighted = in_array($language, self::DENSE, true) ? $count * self::DENSE_WEIGHT : $count;
            // Japanese text is mostly Han with some kana; any real share of kana means Japanese.
            $needed = $language === 'ja' ? 0.1 : $threshold;
            if ($weighted / $weightedTotal >= $needed) {
                return $language;
            }
        }

        return null;
    }

    public static function isLatin(string $text): bool
    {
        return self::detectScript($text) === null;
    }
}
