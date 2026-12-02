<?php

namespace recranet\aitranslator\helpers;

class LocaleHelper
{
    /**
     * DeepL target languages that require (or support) a regional variant.
     */
    private const DEEPL_TARGET_MAP = [
        'en' => 'EN-US',
        'en-us' => 'EN-US',
        'en-gb' => 'EN-GB',
        'pt' => 'PT-PT',
        'pt-pt' => 'PT-PT',
        'pt-br' => 'PT-BR',
        'zh' => 'ZH',
        'zh-cn' => 'ZH',
    ];

    /**
     * Maps a BCP 47 tag (e.g. "nl-NL") to a DeepL target_lang code.
     */
    public static function toDeepLTarget(string $language): string
    {
        $normalized = strtolower(str_replace('_', '-', $language));

        if (isset(self::DEEPL_TARGET_MAP[$normalized])) {
            return self::DEEPL_TARGET_MAP[$normalized];
        }

        return strtoupper(self::primarySubtag($normalized));
    }

    /**
     * Maps a BCP 47 tag to a DeepL source_lang code (no regional variants).
     */
    public static function toDeepLSource(string $language): string
    {
        return strtoupper(self::primarySubtag(strtolower(str_replace('_', '-', $language))));
    }

    private static function primarySubtag(string $language): string
    {
        return explode('-', $language)[0];
    }

    /**
     * Whether a settings rule's language ("de", "de-CH", "*" or empty)
     * applies to a site language such as "de-DE". "de" matches every
     * German variant; "de-CH" only Swiss German.
     */
    public static function matchesRule(string $rule, string $language): bool
    {
        $rule = strtolower(str_replace('_', '-', trim($rule)));
        $language = strtolower(str_replace('_', '-', trim($language)));

        if ($rule === '' || $rule === '*') {
            return true;
        }

        return $rule === $language || str_starts_with($language, $rule . '-');
    }
}
