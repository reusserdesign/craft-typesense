<?php

namespace reusser\search\support;

/**
 * Rule types as editors see them: URL slug and plain-language labels.
 */
final class RuleTypes
{
    public const TYPES = ['pin', 'synonym', 'redirect', 'suggest'];

    private const META = [
        'pin' => ['slug' => 'promoted', 'label' => 'Promoted results', 'singular' => 'promoted result'],
        'synonym' => ['slug' => 'similar-words', 'label' => 'Similar words', 'singular' => 'similar words'],
        'redirect' => ['slug' => 'redirects', 'label' => 'Redirects', 'singular' => 'redirect'],
        'suggest' => ['slug' => 'suggested-searches', 'label' => 'Suggested searches', 'singular' => 'suggested search'],
    ];

    public static function fromSlug(string $slug): ?string
    {
        foreach (self::META as $type => $meta) {
            if ($meta['slug'] === $slug) {
                return $type;
            }
        }

        return null;
    }

    public static function slug(string $type): string
    {
        return self::META[$type]['slug'];
    }

    public static function label(string $type): string
    {
        return self::META[$type]['label'];
    }

    public static function singular(string $type): string
    {
        return self::META[$type]['singular'];
    }
}
