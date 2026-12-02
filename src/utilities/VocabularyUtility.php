<?php

namespace recranet\aitranslator\utilities;

use Craft;
use craft\base\Utility;
use recranet\aitranslator\AiTranslator;

/**
 * CP utility to edit the glossary, term translations and tone of voice.
 * Stored in the database, so it works on production (allowAdminChanges off).
 */
class VocabularyUtility extends Utility
{
    public static function id(): string
    {
        return 'ai-translator-vocabulary';
    }

    public static function displayName(): string
    {
        return Craft::t('ai-translator', 'AI Translator: glossary & tone');
    }

    public static function icon(): ?string
    {
        return 'book';
    }

    public static function contentHtml(): string
    {
        return Craft::$app->getView()->renderTemplate('ai-translator/_vocabulary', [
            'vocabulary' => AiTranslator::getInstance()->vocabulary->get(),
            'languages' => array_values(array_unique(array_map(
                static fn($site) => $site->language,
                Craft::$app->getSites()->getAllSites(),
            ))),
        ]);
    }
}
