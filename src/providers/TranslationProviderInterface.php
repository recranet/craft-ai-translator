<?php

namespace recranet\aitranslator\providers;

use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\models\TranslationContext;
use recranet\aitranslator\models\TranslationItem;

interface TranslationProviderInterface
{
    public static function displayName(): string;

    /**
     * Translates a batch of items, returning the translated strings in the same order.
     *
     * @param TranslationItem[] $items
     * @param string $sourceLanguage BCP 47 language tag of the source site, e.g. "nl-NL"
     * @param string $targetLanguage BCP 47 language tag of the target site
     * @param TranslationContext|null $context Page context, glossary, tone and example translations
     * @return string[]
     * @throws TranslationException
     */
    public function translateBatch(array $items, string $sourceLanguage, string $targetLanguage, ?TranslationContext $context = null): array;
}
