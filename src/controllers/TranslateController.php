<?php

namespace recranet\aitranslator\controllers;

use Craft;
use craft\elements\Entry;
use craft\web\Controller;
use recranet\aitranslator\AiTranslator;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\jobs\TranslateElementJob;
use recranet\aitranslator\models\Settings;
use recranet\aitranslator\models\TranslationItem;
use yii\web\Response;

class TranslateController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requirePermission('ai-translator:translate');

        return parent::beforeAction($action);
    }

    /**
     * Synchronously translates a single element into the given target site.
     * Used by the entry sidebar button.
     */
    public function actionElement(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $elementId = (int)$request->getRequiredBodyParam('elementId');
        $sourceSiteId = (int)$request->getRequiredBodyParam('sourceSiteId');
        $targetSiteId = (int)$request->getRequiredBodyParam('targetSiteId');
        $mode = $this->resolveMode($request->getBodyParam('mode'));
        $overwrite = (bool)$request->getBodyParam('overwrite', AiTranslator::getInstance()->getSettings()->defaultOverwrite);

        $source = Craft::$app->getElements()->getElementById($elementId, Entry::class, $sourceSiteId);

        if (!$source) {
            return $this->asFailure(Craft::t('ai-translator', 'Element not found in the source site.'));
        }

        try {
            $result = AiTranslator::getInstance()->elementTranslator->translateElement(
                $source,
                $targetSiteId,
                $mode,
                $overwrite,
                Craft::$app->getUser()->getId(),
            );
        } catch (TranslationException $e) {
            return $this->asFailure($e->getMessage());
        }

        return $this->asSuccess(
            Craft::t('ai-translator', '{count} fields translated ({skipped} skipped).', [
                'count' => $result['translated'],
                'skipped' => $result['skipped'],
            ]),
            $result,
        );
    }

    /**
     * Queues translation jobs for a set of elements to one or more target sites.
     * Used by the bulk element action.
     */
    public function actionBulk(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $elementIds = array_map('intval', (array)$request->getRequiredBodyParam('elementIds'));
        $sourceSiteId = (int)$request->getRequiredBodyParam('sourceSiteId');
        $targetSiteIds = array_map('intval', (array)$request->getRequiredBodyParam('targetSiteIds'));
        $mode = $this->resolveMode($request->getBodyParam('mode'));
        $overwrite = (bool)$request->getBodyParam('overwrite', AiTranslator::getInstance()->getSettings()->defaultOverwrite);

        $jobCount = $this->queueJobs($elementIds, $sourceSiteId, $targetSiteIds, $mode, $overwrite);

        return $this->asSuccess(
            Craft::t('ai-translator', '{count} translation jobs queued.', ['count' => $jobCount]),
            ['jobCount' => $jobCount],
        );
    }

    /**
     * Translates a single piece of text into the language of the given site.
     * Used by the per-field translate buttons.
     */
    public function actionText(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $text = (string)$request->getRequiredBodyParam('text');
        $format = $request->getBodyParam('format') === TranslationItem::FORMAT_HTML
            ? TranslationItem::FORMAT_HTML
            : TranslationItem::FORMAT_TEXT;
        $targetSiteId = (int)$request->getRequiredBodyParam('targetSiteId');
        $sourceSiteId = (int)$request->getBodyParam('sourceSiteId') ?: Craft::$app->getSites()->getPrimarySite()->id;

        $sourceSite = Craft::$app->getSites()->getSiteById($sourceSiteId);
        $targetSite = Craft::$app->getSites()->getSiteById($targetSiteId);

        if (!$sourceSite || !$targetSite) {
            return $this->asFailure(Craft::t('ai-translator', 'Invalid source or target site.'));
        }

        try {
            $translation = AiTranslator::getInstance()->translations->translateText(
                $text,
                $format,
                $sourceSite->language,
                $targetSite->language,
            );
        } catch (TranslationException $e) {
            return $this->asFailure($e->getMessage());
        }

        return $this->asSuccess(data: ['translation' => $translation]);
    }

    /**
     * Queues translation jobs for every entry in a section.
     * Used by the utility.
     */
    public function actionSection(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $sectionId = (int)$request->getRequiredBodyParam('sectionId');
        $sourceSiteId = (int)$request->getRequiredBodyParam('sourceSiteId');
        $targetSiteIds = array_map('intval', (array)$request->getRequiredBodyParam('targetSiteIds'));
        $mode = $this->resolveMode($request->getBodyParam('mode'));
        $overwrite = (bool)$request->getBodyParam('overwrite');

        $elementIds = Entry::find()
            ->sectionId($sectionId)
            ->siteId($sourceSiteId)
            ->status(null)
            ->ids();

        $jobCount = $this->queueJobs($elementIds, $sourceSiteId, $targetSiteIds, $mode, $overwrite);

        Craft::$app->getSession()->setNotice(
            Craft::t('ai-translator', '{count} translation jobs queued.', ['count' => $jobCount]),
        );

        return $this->redirectToPostedUrl();
    }

    /**
     * @param int[] $elementIds
     * @param int[] $targetSiteIds
     */
    private function queueJobs(array $elementIds, int $sourceSiteId, array $targetSiteIds, string $mode, bool $overwrite): int
    {
        $queue = Craft::$app->getQueue();
        $creatorId = Craft::$app->getUser()->getId();
        $jobCount = 0;

        foreach ($elementIds as $elementId) {
            foreach ($targetSiteIds as $targetSiteId) {
                if ($targetSiteId === $sourceSiteId) {
                    continue;
                }

                $queue->push(new TranslateElementJob([
                    'elementId' => $elementId,
                    'sourceSiteId' => $sourceSiteId,
                    'targetSiteId' => $targetSiteId,
                    'mode' => $mode,
                    'overwrite' => $overwrite,
                    'creatorId' => $creatorId,
                ]));
                $jobCount++;
            }
        }

        return $jobCount;
    }

    private function resolveMode(mixed $mode): string
    {
        if (in_array($mode, [Settings::MODE_DRAFT, Settings::MODE_SAVE], true)) {
            return $mode;
        }

        return AiTranslator::getInstance()->getSettings()->defaultMode;
    }
}
