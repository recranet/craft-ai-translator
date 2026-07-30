<?php

namespace recranet\aitranslator\services;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\models\Site;
use recranet\aitranslator\AiTranslator;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\models\Settings;
use recranet\aitranslator\models\TranslationItem;
use recranet\aitranslator\records\TranslationRecord;
use yii\base\Component;

/**
 * Walks an element's translatable content (title, plain text, rich text,
 * Matrix recursively, SEOmatic) and writes AI translations to the same
 * element in another site — directly or as a draft.
 *
 * Matrix content is applied through the field's serialized (POST-style)
 * format so that Craft manages nested-entry ownership correctly, which
 * keeps draft translations out of the live entry.
 *
 * Every run is tracked in the aitranslator_translations table with a
 * sha1 per translated value, so later runs re-translate only fields whose
 * source changed, and the utility can report missing/outdated translations.
 */
class ElementTranslatorService extends Component
{
    private const CKEDITOR_FIELD = 'craft\ckeditor\Field';
    private const REDACTOR_FIELD = 'craft\redactor\Field';
    private const SEOMATIC_FIELD = 'nystudio107\seomatic\fields\SeoSettings';

    /**
     * @param string $mode Settings::MODE_DRAFT or Settings::MODE_SAVE
     * @return array{translated: int, skipped: int, targetElementId: int, isDraft: bool}
     * @throws TranslationException
     */
    public function translateElement(
        ElementInterface $source,
        int $targetSiteId,
        string $mode,
        bool $overwrite,
        ?int $creatorId = null,
    ): array {
        $sourceSite = Craft::$app->getSites()->getSiteById($source->siteId);
        $targetSite = Craft::$app->getSites()->getSiteById($targetSiteId);

        if (!$sourceSite || !$targetSite) {
            throw new TranslationException('Invalid source or target site.', retryable: false);
        }

        if ($sourceSite->language === $targetSite->language) {
            throw new TranslationException("Source and target site share the same language ({$sourceSite->language}).", retryable: false);
        }

        $target = Craft::$app->getElements()->getElementById($source->id, get_class($source), $targetSiteId);

        if (!$target) {
            throw new TranslationException("Element {$source->id} is not available in site \"{$targetSite->name}\".", retryable: false);
        }

        // Globals don't support drafts
        if ($source instanceof GlobalSet) {
            $mode = Settings::MODE_SAVE;
        }

        $record = TranslationRecord::findOne(['elementId' => $source->id, 'targetSiteId' => $targetSiteId]);

        if ($mode === Settings::MODE_DRAFT) {
            $target = $this->obtainDraft($target, $record, $sourceSite, $creatorId);
        }

        $storedHashes = $record?->fieldHashes ? Json::decodeIfJson($record->fieldHashes) : [];
        $ctx = new CollectContext(is_array($storedHashes) ? $storedHashes : [], $overwrite);

        $this->collectElementUnits($source, $target, $targetSite, $ctx);

        if ($ctx->units !== []) {
            $translations = AiTranslator::getInstance()->translations->translateItems(
                array_map(static fn(array $unit) => $unit['item'], $ctx->units),
                $sourceSite->language,
                $targetSite->language,
            );

            foreach ($ctx->units as $i => $unit) {
                $unit['apply']($translations[$i]);
            }

            // Push assembled Matrix data onto the element after all applies ran
            foreach ($ctx->finalizers as $finalize) {
                $finalize();
            }

            if (!Craft::$app->getElements()->saveElement($target, false)) {
                throw new TranslationException("Failed to save element {$target->id}: " . implode('; ', $target->getFirstErrors()), retryable: false);
            }
        }

        $this->saveRecord($record, $source, $target, $targetSiteId, $mode, $ctx);

        return [
            'translated' => count($ctx->units),
            'skipped' => $ctx->skipped,
            'targetElementId' => $target->id,
            'isDraft' => $mode === Settings::MODE_DRAFT,
        ];
    }

    /**
     * Reuses the draft from a previous AI-translation run when it still
     * exists; otherwise creates a fresh one. Prevents stacking a new draft
     * per run (and per queue retry).
     */
    private function obtainDraft(
        ElementInterface $target,
        ?TranslationRecord $record,
        Site $sourceSite,
        ?int $creatorId,
    ): ElementInterface {
        if ($record?->draftId) {
            // Note: a draft is its own element; don't filter on the canonical id
            $existing = $target::find()
                ->draftId($record->draftId)
                ->siteId($target->siteId)
                ->status(null)
                ->one();

            if ($existing) {
                return $existing;
            }
        }

        return Craft::$app->getDrafts()->createDraft(
            $target,
            $creatorId,
            Craft::t('ai-translator', 'AI translation from {site}', ['site' => $sourceSite->name]),
            Craft::t('ai-translator', 'Machine translated from {language}. Review before publishing.', ['language' => $sourceSite->language]),
        );
    }

    /**
     * Upserts the tracking record: which unit keys were translated from which
     * source values. Hashes of units skipped this run carry over; keys that no
     * longer exist in the source are pruned.
     */
    private function saveRecord(
        ?TranslationRecord $record,
        ElementInterface $source,
        ElementInterface $target,
        int $targetSiteId,
        string $mode,
        CollectContext $ctx,
    ): void {
        $translatedKeys = array_flip(array_column($ctx->units, 'key'));

        $hashes = [];
        foreach ($ctx->sourceHashes as $key => $hash) {
            if (isset($translatedKeys[$key])) {
                $hashes[$key] = $hash;
            } elseif (isset($ctx->storedHashes[$key])) {
                $hashes[$key] = $ctx->storedHashes[$key];
            }
        }

        if (!$record) {
            $record = new TranslationRecord();
            $record->elementId = $source->id;
            $record->targetSiteId = $targetSiteId;
        }

        $record->sourceSiteId = (int)$source->siteId;
        $record->draftId = $mode === Settings::MODE_DRAFT ? $target->draftId : null;
        $record->fieldHashes = Json::encode($hashes);
        $record->save(false);
    }

    /**
     * Collects units for the top-level element: direct writes to $target,
     * Matrix fields via serialized data + finalizer.
     */
    private function collectElementUnits(
        ElementInterface $source,
        ElementInterface $target,
        Site $targetSite,
        CollectContext $ctx,
    ): void {
        if ($source::hasTitles() && $this->isTitleTranslatable($source)) {
            $sourceTitle = (string)$source->title;

            if ($this->shouldTranslate('title', $sourceTitle, (string)$target->title, $ctx)) {
                $sourceSlug = (string)$source->slug;
                $updateSlug = AiTranslator::getInstance()->getSettings()->updateSlugs
                    && ($ctx->overwrite || (string)$target->slug === $sourceSlug || trim((string)$target->slug) === '');

                $ctx->units[] = [
                    'key' => 'title',
                    'item' => new TranslationItem($sourceTitle),
                    'apply' => function (string $translation) use ($target, $targetSite, $updateSlug): void {
                        $target->title = $translation;

                        if ($updateSlug) {
                            $target->slug = ElementHelper::generateSlug($translation, null, $targetSite->language);
                        }
                    },
                ];
            } elseif (trim($sourceTitle) !== '') {
                $ctx->skipped++;
            }
        }

        foreach ($source->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $handle = $field->handle;

            // Matrix: always recurse — nested entries carry their own translatable fields
            if ($field instanceof Matrix) {
                $data = [];
                $before = count($ctx->units);
                $this->collectMatrixData($source, $target, $handle, $handle . '.', $ctx, $data);

                if (count($ctx->units) > $before) {
                    $ctx->finalizers[] = function () use ($target, $handle, &$data): void {
                        $target->setFieldValue($handle, $data);
                    };
                }
                continue;
            }

            if (!$field->getIsTranslatable($source)) {
                continue;
            }

            if ($format = $this->textFormatForField($field)) {
                $sourceValue = (string)$source->getFieldValue($handle);

                if ($this->shouldTranslate($handle, $sourceValue, (string)$target->getFieldValue($handle), $ctx)) {
                    $ctx->units[] = [
                        'key' => $handle,
                        'item' => new TranslationItem($sourceValue, $format),
                        'apply' => function (string $translation) use ($target, $handle): void {
                            $target->setFieldValue($handle, $translation);
                        },
                    ];
                } elseif (trim($sourceValue) !== '') {
                    $ctx->skipped++;
                }
                continue;
            }

            if ($this->fieldIs($field, self::SEOMATIC_FIELD)) {
                $this->collectSeomaticUnits($source, $target, $handle, $ctx);
            }
        }
    }

    /**
     * Builds POST-style Matrix data for $target while registering translation
     * units that write into it. $out always contains ALL target nested entries
     * (in order) — omitting one would delete it on save.
     */
    private function collectMatrixData(
        ElementInterface $source,
        ElementInterface $target,
        string $handle,
        string $keyPrefix,
        CollectContext $ctx,
        array &$out,
    ): void {
        try {
            /** @var Entry[] $sourceNested */
            $sourceNested = $source->getFieldValue($handle)->status(null)->all();
            /** @var Entry[] $targetNested */
            $targetNested = $target->getFieldValue($handle)->status(null)->all();
        } catch (\Throwable $e) {
            Craft::warning("Could not load Matrix field \"{$handle}\": {$e->getMessage()}", __METHOD__);
            return;
        }

        // Match nested entries across sites/drafts via their canonical id
        $sourceByCanonicalId = [];
        foreach ($sourceNested as $nested) {
            $sourceByCanonicalId[$nested->getCanonicalId()] = $nested;
        }

        foreach ($targetNested as $nested) {
            $out[$nested->id] = [
                'type' => $nested->getType()->handle,
                'enabled' => (bool)$nested->enabled,
                'fields' => [],
            ];

            $sourceMatch = $sourceByCanonicalId[$nested->getCanonicalId()] ?? null;

            if ($sourceMatch) {
                // Key on the canonical (source) nested id: stable across sites and drafts
                $nestedPrefix = $keyPrefix . $sourceMatch->id . '.';
                $this->collectNestedEntryData($sourceMatch, $nested, $nestedPrefix, $ctx, $out[$nested->id]);
            }
        }
    }

    /**
     * Collects units for one nested entry; applies write into $entryData
     * ('title' / 'fields' keys) rather than onto the element.
     */
    private function collectNestedEntryData(
        Entry $source,
        Entry $target,
        string $keyPrefix,
        CollectContext $ctx,
        array &$entryData,
    ): void {
        if ($this->isTitleTranslatable($source)) {
            $sourceTitle = (string)$source->title;

            if ($this->shouldTranslate($keyPrefix . 'title', $sourceTitle, (string)$target->title, $ctx)) {
                $ctx->units[] = [
                    'key' => $keyPrefix . 'title',
                    'item' => new TranslationItem($sourceTitle),
                    'apply' => function (string $translation) use (&$entryData): void {
                        $entryData['title'] = $translation;
                    },
                ];
            } elseif (trim($sourceTitle) !== '') {
                $ctx->skipped++;
            }
        }

        foreach ($source->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $handle = $field->handle;

            if ($field instanceof Matrix) {
                $entryData['fields'][$handle] = [];
                $before = count($ctx->units);
                $this->collectMatrixData($source, $target, $handle, $keyPrefix . $handle . '.', $ctx, $entryData['fields'][$handle]);

                // Setting a Matrix value replaces the full set of nested entries,
                // so only include it when something in it will actually change
                if (count($ctx->units) === $before) {
                    unset($entryData['fields'][$handle]);
                }
                continue;
            }

            if (!$field->getIsTranslatable($source)) {
                continue;
            }

            if ($format = $this->textFormatForField($field)) {
                $sourceValue = (string)$source->getFieldValue($handle);
                $key = $keyPrefix . $handle;

                if ($this->shouldTranslate($key, $sourceValue, (string)$target->getFieldValue($handle), $ctx)) {
                    $ctx->units[] = [
                        'key' => $key,
                        'item' => new TranslationItem($sourceValue, $format),
                        'apply' => function (string $translation) use (&$entryData, $handle): void {
                            $entryData['fields'][$handle] = $translation;
                        },
                    ];
                } elseif (trim($sourceValue) !== '') {
                    $ctx->skipped++;
                }
            }
        }
    }

    /**
     * Translates SEOmatic meta title/description/keywords on the field value object.
     */
    private function collectSeomaticUnits(
        ElementInterface $source,
        ElementInterface $target,
        string $handle,
        CollectContext $ctx,
    ): void {
        try {
            $sourceVars = $source->getFieldValue($handle)->metaGlobalVars ?? null;
            $targetValue = $target->getFieldValue($handle);
            $targetVars = $targetValue->metaGlobalVars ?? null;

            if (!$sourceVars || !$targetVars) {
                return;
            }

            $applied = false;

            foreach (['seoTitle', 'seoDescription', 'seoKeywords'] as $property) {
                $sourceText = (string)($sourceVars->$property ?? '');
                $key = $handle . '.' . $property;

                if ($this->shouldTranslate($key, $sourceText, (string)($targetVars->$property ?? ''), $ctx)) {
                    $applied = true;
                    $ctx->units[] = [
                        'key' => $key,
                        'item' => new TranslationItem($sourceText),
                        'apply' => function (string $translation) use ($targetVars, $property): void {
                            $targetVars->$property = $translation;
                        },
                    ];
                } elseif (trim($sourceText) !== '') {
                    $ctx->skipped++;
                }
            }

            if ($applied) {
                $target->setFieldValue($handle, $targetValue);
            }
        } catch (\Throwable $e) {
            Craft::warning("Could not translate SEOmatic field \"{$handle}\": {$e->getMessage()}", __METHOD__);
        }
    }

    /**
     * Returns the TranslationItem format for simple text fields, or null
     * when the field type is not supported.
     */
    private function textFormatForField(FieldInterface $field): ?string
    {
        if ($field instanceof PlainText) {
            return TranslationItem::FORMAT_TEXT;
        }

        if ($this->fieldIs($field, self::CKEDITOR_FIELD) || $this->fieldIs($field, self::REDACTOR_FIELD)) {
            return TranslationItem::FORMAT_HTML;
        }

        return null;
    }

    /**
     * Decides whether a value needs translating and records its source hash.
     *
     * - source empty: never
     * - overwrite: always
     * - previously AI-translated (stored hash): only when the source changed since
     * - never AI-translated: when the target is empty or still an untranslated
     *   copy of the source; a deviating target is assumed manually translated
     */
    private function shouldTranslate(string $key, string $sourceValue, string $targetValue, CollectContext $ctx): bool
    {
        $sourceValue = trim($sourceValue);

        if ($sourceValue === '') {
            return false;
        }

        $hash = sha1($sourceValue);
        $ctx->sourceHashes[$key] = $hash;

        if ($ctx->overwrite) {
            return true;
        }

        $stored = $ctx->storedHashes[$key] ?? null;

        if ($stored !== null) {
            return $stored !== $hash;
        }

        $targetValue = trim($targetValue);

        return $targetValue === '' || $targetValue === $sourceValue;
    }

    private function isTitleTranslatable(ElementInterface $element): bool
    {
        if ($element instanceof Entry) {
            try {
                $type = $element->getType();

                // Auto-generated titles (titleFormat) are re-rendered on save; translating them is pointless
                return $type->hasTitleField && $type->titleTranslationMethod !== 'none';
            } catch (\Throwable) {
                return true;
            }
        }

        return true;
    }

    private function fieldIs(FieldInterface $field, string $class): bool
    {
        return class_exists($class) && $field instanceof $class;
    }
}
