<?php

namespace recranet\aitranslator\jobs;

use Craft;
use craft\elements\Entry;
use craft\queue\BaseJob;
use recranet\aitranslator\AiTranslator;
use recranet\aitranslator\models\Settings;

class TranslateElementJob extends BaseJob
{
    public int $elementId;
    public string $elementType = Entry::class;
    public int $sourceSiteId;
    public int $targetSiteId;
    public string $mode = Settings::MODE_DRAFT;
    public bool $overwrite = false;
    public ?int $creatorId = null;

    /**
     * User whose permissions this job runs under — re-checked at execution time,
     * so revoking access also stops jobs that are already queued.
     */
    public ?int $authorizeUserId = null;

    public function execute($queue): void
    {
        $source = Craft::$app->getElements()->getElementById($this->elementId, $this->elementType, $this->sourceSiteId);

        if (!$source) {
            Craft::warning("AI Translator: element {$this->elementId} not found in site {$this->sourceSiteId}.", __METHOD__);
            return;
        }

        AiTranslator::getInstance()->elementTranslator->translateElement(
            $source,
            $this->targetSiteId,
            $this->mode,
            $this->overwrite,
            $this->creatorId,
            $this->authorizeUserId,
        );
    }

    protected function defaultDescription(): ?string
    {
        $targetSite = Craft::$app->getSites()->getSiteById($this->targetSiteId);
        $element = $this->elementType
            ? Craft::$app->getElements()->getElementById($this->elementId, $this->elementType, $this->sourceSiteId)
            : null;
        $title = trim((string)($element?->title ?? ''));

        return Craft::t('ai-translator', 'Translating “{title}” to {site}', [
            'title' => $title !== '' ? $title : '#' . $this->elementId,
            'site' => $targetSite?->name ?? $this->targetSiteId,
        ]);
    }
}
