<?php

namespace recranet\aitranslator\elements\actions;

use Craft;
use craft\base\ElementAction;

/**
 * Bulk "Translate with AI" action on entry indexes. Opens the shared
 * translate modal (see translator.js) and queues jobs per element/site.
 */
class TranslateElementsAction extends ElementAction
{
    public static function displayName(): string
    {
        return Craft::t('ai-translator', 'Translate with AI');
    }

    public function getTriggerHtml(): ?string
    {
        Craft::$app->getView()->registerJsWithVars(fn($type) => <<<JS
            (() => {
                new Craft.ElementActionTrigger({
                    type: $type,
                    bulk: true,
                    activate: (selectedItems, elementIndex) => {
                        Craft.AiTranslator.openBulkModal(
                            elementIndex.getSelectedElementIds(),
                            elementIndex.siteId,
                            elementIndex.elementType
                        );
                    },
                });
            })();
        JS, [static::class]);

        return null;
    }
}
