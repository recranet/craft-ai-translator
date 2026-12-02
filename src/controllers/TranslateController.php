<?php

namespace recranet\aitranslator\controllers;

use Craft;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\web\Controller;
use recranet\aitranslator\AiTranslator;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\jobs\TranslateElementJob;
use recranet\aitranslator\models\Settings;
use recranet\aitranslator\models\TranslationItem;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

class TranslateController extends Controller
{
    private const ELEMENT_TYPES = [Entry::class, Category::class, GlobalSet::class];

    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requirePermission('ai-translator:translate');

        return parent::beforeAction($action);
    }

    /**
     * Synchronously translates a single element into the given target site.
     * Used by the entry/category sidebar button.
     */
    public function actionElement(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $elementId = (int)$request->getRequiredBodyParam('elementId');
        $elementType = $this->resolveElementType($request->getBodyParam('elementType'));
        $sourceSiteId = (int)$request->getRequiredBodyParam('sourceSiteId');
        $targetSiteId = (int)$request->getRequiredBodyParam('targetSiteId');
        $mode = $this->resolveMode($request->getBodyParam('mode'));
        $overwrite = (bool)$request->getBodyParam('overwrite', AiTranslator::getInstance()->getSettings()->defaultOverwrite);

        $source = Craft::$app->getElements()->getElementById($elementId, $elementType, $sourceSiteId);

        if (!$source) {
            return $this->asFailure(Craft::t('ai-translator', 'Element not found in the source site.'));
        }

        // The editor's own unsaved changes on this element and site
        $intoDraft = null;
        $provisionalDraftId = (int)$request->getBodyParam('provisionalDraftId');

        if ($provisionalDraftId) {
            $intoDraft = $elementType::find()
                ->draftId($provisionalDraftId)
                ->provisionalDrafts(true)
                ->siteId($targetSiteId)
                ->status(null)
                ->one();

            if (!$intoDraft || (int)$intoDraft->creatorId !== (int)Craft::$app->getUser()->getId()) {
                return $this->asFailure(Craft::t('ai-translator', 'Your unsaved changes couldn’t be found. Reload the page and try again.'));
            }
        }

        try {
            $result = AiTranslator::getInstance()->elementTranslator->translateElement(
                $source,
                $targetSiteId,
                $mode,
                $overwrite,
                Craft::$app->getUser()->getId(),
                Craft::$app->getUser()->getId(),
                $intoDraft,
            );
        } catch (TranslationException $e) {
            return $this->asFailure($e->getMessage());
        }

        if ($intoDraft) {
            return $this->asSuccess(
                Craft::t('ai-translator', '{count} fields translated into your unsaved changes. Review them and save.', [
                    'count' => $result['translated'],
                ]),
                $result,
            );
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
        $elementType = $this->resolveElementType($request->getBodyParam('elementType'));
        $sourceSiteId = (int)$request->getRequiredBodyParam('sourceSiteId');
        $targetSiteIds = array_map('intval', (array)$request->getRequiredBodyParam('targetSiteIds'));
        $mode = $this->resolveMode($request->getBodyParam('mode'));
        $overwrite = (bool)$request->getBodyParam('overwrite', AiTranslator::getInstance()->getSettings()->defaultOverwrite);

        $jobCount = $this->queueJobs($elementIds, $elementType, $sourceSiteId, $targetSiteIds, $mode, $overwrite);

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

        $editableIds = array_map(
            static fn($section) => (int)$section->id,
            Craft::$app->getEntries()->getEditableSections(),
        );

        if (!in_array($sectionId, $editableIds, true)) {
            throw new ForbiddenHttpException('You don’t have permission to edit entries in that section.');
        }

        $elementIds = Entry::find()
            ->sectionId($sectionId)
            ->siteId($sourceSiteId)
            ->status(null)
            ->ids();

        return $this->queueFromUtility($elementIds, Entry::class, $sourceSiteId);
    }

    /**
     * Queues translation jobs for every category in a group.
     * Used by the utility.
     */
    public function actionCategoryGroup(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $groupId = (int)$request->getRequiredBodyParam('groupId');
        $sourceSiteId = (int)$request->getRequiredBodyParam('sourceSiteId');

        if (!in_array($groupId, Craft::$app->getCategories()->getEditableGroupIds(), true)) {
            throw new ForbiddenHttpException('You don’t have permission to edit categories in that group.');
        }

        $elementIds = Category::find()
            ->groupId($groupId)
            ->siteId($sourceSiteId)
            ->status(null)
            ->ids();

        return $this->queueFromUtility($elementIds, Category::class, $sourceSiteId);
    }

    /**
     * Queues translation jobs for all global sets.
     * Used by the utility.
     */
    public function actionGlobals(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $sourceSiteId = (int)$request->getRequiredBodyParam('sourceSiteId');

        // Only sets the user may actually edit — globals always save straight to live
        $elementIds = GlobalSet::find()
            ->siteId($sourceSiteId)
            ->id(Craft::$app->getGlobals()->getEditableSetIds() ?: ['and', null])
            ->ids();

        return $this->queueFromUtility($elementIds, GlobalSet::class, $sourceSiteId);
    }

    /**
     * Shared tail for the utility bulk actions: reads target sites + mode from
     * the request, queues jobs and redirects back with a notice.
     *
     * @param int[] $elementIds
     */
    private function queueFromUtility(array $elementIds, string $elementType, int $sourceSiteId): Response
    {
        $request = Craft::$app->getRequest();
        $targetSiteIds = array_map('intval', (array)$request->getRequiredBodyParam('targetSiteIds'));
        $mode = $this->resolveMode($request->getBodyParam('mode'));
        $overwrite = (bool)$request->getBodyParam('overwrite');

        $jobCount = $this->queueJobs($elementIds, $elementType, $sourceSiteId, $targetSiteIds, $mode, $overwrite);

        Craft::$app->getSession()->setNotice(
            Craft::t('ai-translator', '{count} translation jobs queued.', ['count' => $jobCount]),
        );

        return $this->redirectToPostedUrl();
    }

    /**
     * @param int[] $elementIds
     * @param int[] $targetSiteIds
     */
    private function queueJobs(array $elementIds, string $elementType, int $sourceSiteId, array $targetSiteIds, string $mode, bool $overwrite): int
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
                    'elementType' => $elementType,
                    'sourceSiteId' => $sourceSiteId,
                    'targetSiteId' => $targetSiteId,
                    'mode' => $mode,
                    'overwrite' => $overwrite,
                    'creatorId' => $creatorId,
                    'authorizeUserId' => $creatorId,
                ]));
                $jobCount++;
            }
        }

        return $jobCount;
    }

    private function resolveElementType(mixed $elementType): string
    {
        if ($elementType === null || $elementType === '') {
            return Entry::class;
        }

        if (!in_array($elementType, self::ELEMENT_TYPES, true)) {
            throw new BadRequestHttpException("Unsupported element type: {$elementType}");
        }

        return $elementType;
    }

    private function resolveMode(mixed $mode): string
    {
        if (in_array($mode, [Settings::MODE_DRAFT, Settings::MODE_SAVE], true)) {
            return $mode;
        }

        return AiTranslator::getInstance()->getSettings()->defaultMode;
    }
}
