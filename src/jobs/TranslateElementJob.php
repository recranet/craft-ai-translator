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
        );
    }

    protected function defaultDescription(): ?string
    {
        $targetSite = Craft::$app->getSites()->getSiteById($this->targetSiteId);

        return Craft::t('ai-translator', 'Translating element {id} to {site}', [
            'id' => $this->elementId,
            'site' => $targetSite?->name ?? $this->targetSiteId,
        ]);
    }
}
