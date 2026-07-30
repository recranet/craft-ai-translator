<?php

namespace recranet\aitranslator\utilities;

use Craft;
use craft\base\Utility;
use craft\elements\Entry;
use recranet\aitranslator\AiTranslator;

/**
 * CP utility: per-section/site entry counts plus a bulk "translate section" form.
 */
class TranslateUtility extends Utility
{
    public static function id(): string
    {
        return 'ai-translator';
    }

    public static function displayName(): string
    {
        return Craft::t('ai-translator', 'AI Translator');
    }

    public static function icon(): ?string
    {
        return 'language';
    }

    public static function contentHtml(): string
    {
        $sites = Craft::$app->getSites()->getAllSites();
        $sections = Craft::$app->getEntries()->getAllSections();

        $rows = [];
        foreach ($sections as $section) {
            $counts = [];
            foreach ($sites as $site) {
                $counts[$site->id] = Entry::find()
                    ->sectionId($section->id)
                    ->siteId($site->id)
                    ->status(null)
                    ->count();
            }
            $rows[] = ['section' => $section, 'counts' => $counts];
        }

        return Craft::$app->getView()->renderTemplate('ai-translator/_utility', [
            'sites' => $sites,
            'rows' => $rows,
            'settings' => AiTranslator::getInstance()->getSettings(),
        ]);
    }
}
