<?php

namespace recranet\aitranslator\services;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\fields\Matrix;
use craft\fields\PlainText;
use recranet\aitranslator\AiTranslator;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\models\Settings;
use recranet\aitranslator\models\TranslationItem;
use yii\base\Component;

/**
 * Walks an element's translatable content (title, plain text, rich text,
 * Matrix recursively, SEOmatic) and writes AI translations to the same
 * element in another site — directly or as a draft.
 *
 * Matrix content is applied through the field's serialized (POST-style)
 * format so that Craft manages nested-entry ownership correctly, which
 * keeps draft translations out of the live entry.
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
            throw new TranslationException('Invalid source or target site.');
        }

        if ($sourceSite->language === $targetSite->language) {
            throw new TranslationException("Source and target site share the same language ({$sourceSite->language}).");
        }

        $target = Craft::$app->getElements()->getElementById($source->id, get_class($source), $targetSiteId);

        if (!$target) {
            throw new TranslationException("Element {$source->id} is not available in site \"{$targetSite->name}\".");
        }

        if ($mode === Settings::MODE_DRAFT) {
            $target = Craft::$app->getDrafts()->createDraft(
                $target,
                $creatorId,
                Craft::t('ai-translator', 'AI translation from {site}', ['site' => $sourceSite->name]),
                Craft::t('ai-translator', 'Machine translated from {language}. Review before publishing.', ['language' => $sourceSite->language]),
            );
        }

        $units = [];
        $finalizers = [];
        $skipped = 0;
        $this->collectElementUnits($source, $target, $overwrite, $units, $finalizers, $skipped);

        if ($units !== []) {
            $translations = AiTranslator::getInstance()->translations->translateItems(
                array_map(static fn(array $unit) => $unit['item'], $units),
                $sourceSite->language,
                $targetSite->language,
            );

            foreach ($units as $i => $unit) {
                $unit['apply']($translations[$i]);
            }

            // Push assembled Matrix data onto the element after all applies ran
            foreach ($finalizers as $finalize) {
                $finalize();
            }

            if (!Craft::$app->getElements()->saveElement($target, false)) {
                throw new TranslationException("Failed to save element {$target->id}: " . implode('; ', $target->getFirstErrors()));
            }
        }

        return [
            'translated' => count($units),
            'skipped' => $skipped,
            'targetElementId' => $target->id,
            'isDraft' => $mode === Settings::MODE_DRAFT,
        ];
    }

    /**
     * Collects units for the top-level element: direct writes to $target,
     * Matrix fields via serialized data + finalizer.
     */
    private function collectElementUnits(
        ElementInterface $source,
        ElementInterface $target,
        bool $overwrite,
        array &$units,
        array &$finalizers,
        int &$skipped,
    ): void {
        if ($source instanceof Entry && $this->isTitleTranslatable($source)) {
            $sourceTitle = (string)$source->title;

            if ($this->shouldTranslate($sourceTitle, (string)$target->title, $overwrite)) {
                $units[] = [
                    'item' => new TranslationItem($sourceTitle),
                    'apply' => function (string $translation) use ($target): void {
                        $target->title = $translation;
                    },
                ];
            } elseif (trim($sourceTitle) !== '') {
                $skipped++;
            }
        }

        foreach ($source->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $handle = $field->handle;

            // Matrix: always recurse — nested entries carry their own translatable fields
            if ($field instanceof Matrix) {
                $data = [];
                $before = count($units);
                $this->collectMatrixData($source, $target, $handle, $overwrite, $units, $skipped, $data);

                if (count($units) > $before) {
                    $finalizers[] = function () use ($target, $handle, &$data): void {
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

                if ($this->shouldTranslate($sourceValue, (string)$target->getFieldValue($handle), $overwrite)) {
                    $units[] = [
                        'item' => new TranslationItem($sourceValue, $format),
                        'apply' => function (string $translation) use ($target, $handle): void {
                            $target->setFieldValue($handle, $translation);
                        },
                    ];
                } elseif (trim($sourceValue) !== '') {
                    $skipped++;
                }
                continue;
            }

            if ($this->fieldIs($field, self::SEOMATIC_FIELD)) {
                $this->collectSeomaticUnits($source, $target, $handle, $overwrite, $units, $skipped);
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
        bool $overwrite,
        array &$units,
        int &$skipped,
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
                $this->collectNestedEntryData($sourceMatch, $nested, $overwrite, $units, $skipped, $out[$nested->id]);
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
        bool $overwrite,
        array &$units,
        int &$skipped,
        array &$entryData,
    ): void {
        if ($this->isTitleTranslatable($source)) {
            $sourceTitle = (string)$source->title;

            if ($this->shouldTranslate($sourceTitle, (string)$target->title, $overwrite)) {
                $units[] = [
                    'item' => new TranslationItem($sourceTitle),
                    'apply' => function (string $translation) use (&$entryData): void {
                        $entryData['title'] = $translation;
                    },
                ];
            } elseif (trim($sourceTitle) !== '') {
                $skipped++;
            }
        }

        foreach ($source->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $handle = $field->handle;

            if ($field instanceof Matrix) {
                $entryData['fields'][$handle] = [];
                $before = count($units);
                $this->collectMatrixData($source, $target, $handle, $overwrite, $units, $skipped, $entryData['fields'][$handle]);

                // Setting a Matrix value replaces the full set of nested entries,
                // so only include it when something in it will actually change
                if (count($units) === $before) {
                    unset($entryData['fields'][$handle]);
                }
                continue;
            }

            if (!$field->getIsTranslatable($source)) {
                continue;
            }

            if ($format = $this->textFormatForField($field)) {
                $sourceValue = (string)$source->getFieldValue($handle);

                if ($this->shouldTranslate($sourceValue, (string)$target->getFieldValue($handle), $overwrite)) {
                    $units[] = [
                        'item' => new TranslationItem($sourceValue, $format),
                        'apply' => function (string $translation) use (&$entryData, $handle): void {
                            $entryData['fields'][$handle] = $translation;
                        },
                    ];
                } elseif (trim($sourceValue) !== '') {
                    $skipped++;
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
        bool $overwrite,
        array &$units,
        int &$skipped,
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

                if ($this->shouldTranslate($sourceText, (string)($targetVars->$property ?? ''), $overwrite)) {
                    $applied = true;
                    $units[] = [
                        'item' => new TranslationItem($sourceText),
                        'apply' => function (string $translation) use ($targetVars, $property): void {
                            $targetVars->$property = $translation;
                        },
                    ];
                } elseif (trim($sourceText) !== '') {
                    $skipped++;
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
     * Translate when the source has content and the target is empty or still
     * an untranslated copy of the source. Overwrite mode always translates.
     */
    private function shouldTranslate(string $sourceValue, string $targetValue, bool $overwrite): bool
    {
        if (trim($sourceValue) === '') {
            return false;
        }

        if ($overwrite) {
            return true;
        }

        $targetValue = trim($targetValue);

        return $targetValue === '' || $targetValue === trim($sourceValue);
    }

    private function isTitleTranslatable(Entry $entry): bool
    {
        try {
            $type = $entry->getType();

            // Auto-generated titles (titleFormat) are re-rendered on save; translating them is pointless
            return $type->hasTitleField && $type->titleTranslationMethod !== 'none';
        } catch (\Throwable) {
            return true;
        }
    }

    private function fieldIs(FieldInterface $field, string $class): bool
    {
        return class_exists($class) && $field instanceof $class;
    }
}
