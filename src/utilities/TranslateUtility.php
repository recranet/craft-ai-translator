<?php

namespace recranet\aitranslator\utilities;

use Craft;
use craft\base\Utility;
use craft\db\Query;
use craft\elements\Entry;
use recranet\aitranslator\AiTranslator;
use yii\db\Expression;

/**
 * CP utility: translation status per section/site (translated, outdated,
 * missing) plus bulk translate forms for sections, category groups and globals.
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
        return Craft::getAlias('@recranet/aitranslator/icon-mask.svg');
    }

    public static function contentHtml(): string
    {
        // Scope to what the user may actually reach, so the utility can't be used
        // to enumerate sections/groups/sites they have no access to
        $sites = Craft::$app->getSites()->getEditableSites();
        $sections = Craft::$app->getEntries()->getEditableSections();

        $rows = [];
        foreach ($sections as $section) {
            $totals = [];
            foreach ($sites as $site) {
                $totals[$site->id] = Entry::find()
                    ->sectionId($section->id)
                    ->siteId($site->id)
                    ->status(null)
                    ->count();
            }

            $rows[] = [
                'section' => $section,
                'totals' => $totals,
                'status' => self::translationStatus($section->id),
            ];
        }

        return Craft::$app->getView()->renderTemplate('ai-translator/_utility', [
            'sites' => $sites,
            'rows' => $rows,
            'categoryGroups' => Craft::$app->getCategories()->getEditableGroups(),
            'globalSetCount' => count(Craft::$app->getGlobals()->getEditableSetIds()),
            'settings' => AiTranslator::getInstance()->getSettings(),
        ]);
    }

    /**
     * Per target site: how many entries in the section have an AI-translation
     * record, and how many of those are outdated (source element saved after
     * the last translation run).
     *
     * @return array<int, array{translated: int, outdated: int}>
     */
    private static function translationStatus(int $sectionId): array
    {
        $results = (new Query())
            ->select([
                'targetSiteId' => 'r.targetSiteId',
                'translated' => new Expression('COUNT(*)'),
                'outdated' => new Expression('SUM(CASE WHEN el.dateUpdated > r.dateUpdated THEN 1 ELSE 0 END)'),
            ])
            ->from(['r' => '{{%aitranslator_translations}}'])
            ->innerJoin(['en' => '{{%entries}}'], '[[en.id]] = [[r.elementId]]')
            ->innerJoin(['el' => '{{%elements}}'], '[[el.id]] = [[r.elementId]]')
            ->where(['en.sectionId' => $sectionId])
            ->groupBy('r.targetSiteId')
            ->all();

        $status = [];
        foreach ($results as $row) {
            $status[(int)$row['targetSiteId']] = [
                'translated' => (int)$row['translated'],
                'outdated' => (int)$row['outdated'],
            ];
        }

        return $status;
    }
}
