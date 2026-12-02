<?php

namespace recranet\aitranslator\models;

/**
 * Everything around the texts that helps a translator get them right:
 * which page they belong to, the site's glossary and tone for the target
 * language, and earlier (human-reviewed) translations from the same site
 * to follow in style and terminology.
 */
class TranslationContext
{
    /**
     * @param array<array{source: string, target: string}> $glossary Fixed term translations for the target language
     * @param array<array{source: string, target: string}> $examples Existing source/target pairs from the site
     */
    public function __construct(
        public string $siteName = '',
        public string $pageTitle = '',
        public string $pageType = '',
        public array $glossary = [],
        public string $tone = '',
        public array $examples = [],
    ) {
    }
}
