<?php

namespace recranet\aitranslator\services;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\elements\User;
use craft\fields\ContentBlock;
use craft\fields\Link;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\fields\Table;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\models\Site;
use recranet\aitranslator\AiTranslator;
use recranet\aitranslator\errors\TranslationException;
use recranet\aitranslator\models\Settings;
use recranet\aitranslator\models\TranslationContext;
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

    /** Recommended max lengths for SEO meta fields. */
    private const SEO_MAX_LENGTH = ['seoTitle' => 60, 'seoDescription' => 160];

    /**
     * @param string $mode Settings::MODE_DRAFT or Settings::MODE_SAVE
     * @param int|null $authorizeUserId User whose permissions gate this translation.
     *                 Required for anything reachable from the web; pass null only
     *                 from console commands and programmatic use.
     * @return array{translated: int, skipped: int, targetElementId: int, isDraft: bool}
     * @throws TranslationException
     */
    public function translateElement(
        ElementInterface $source,
        int $targetSiteId,
        string $mode,
        bool $overwrite,
        ?int $creatorId = null,
        ?int $authorizeUserId = null,
        ?ElementInterface $intoDraft = null,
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
            $intoDraft = null;
        }

        // Translating into the editor's own unsaved changes (a provisional
        // draft): the translation shows up in their form, and lands live when
        // they save — together with their other edits
        if ($intoDraft) {
            if (
                !$intoDraft->getIsDraft()
                || $intoDraft->getCanonicalId() !== $target->getCanonicalId()
                || (int)$intoDraft->siteId !== $targetSiteId
            ) {
                throw new TranslationException('The draft doesn’t belong to this element and site.', retryable: false);
            }

            $mode = Settings::MODE_DRAFT;
        }

        $this->authorize($source, $intoDraft ?? $target, $mode, $authorizeUserId);

        $record = TranslationRecord::findOne(['elementId' => $source->id, 'targetSiteId' => $targetSiteId]);
        $isDraftMode = $mode === Settings::MODE_DRAFT;
        $draftIsNew = false;

        if ($intoDraft) {
            // Hashes from another draft say nothing about this one
            $draftIsNew = (int)$record?->draftId !== (int)$intoDraft->draftId;
            $target = $intoDraft;
        } elseif ($isDraftMode) {
            [$target, $draftIsNew] = $this->obtainDraft($target, $record, $sourceSite, $creatorId);
        }

        // Draft-mode and live-mode translations are tracked separately: content
        // that only exists in a draft must not make the canonical element look
        // translated. A brand-new draft carries no AI content yet, so its stale
        // hashes are ignored — the value comparison in shouldTranslate() then
        // distinguishes an applied draft (target differs from source, leave it)
        // from a discarded one (target still equals source, translate again).
        $storedJson = $isDraftMode ? $record?->draftFieldHashes : $record?->fieldHashes;

        if ($draftIsNew) {
            $storedJson = null;
        }

        $storedHashes = $storedJson ? Json::decodeIfJson($storedJson) : [];
        $ctx = new CollectContext(is_array($storedHashes) ? $storedHashes : [], $overwrite);

        $this->collectElementUnits($source, $target, $targetSite, $ctx);

        if ($ctx->changeCount() > 0) {
            $translations = $ctx->units === [] ? [] : AiTranslator::getInstance()->translations->translateItems(
                array_map(static fn(array $unit) => $unit['item'], $ctx->units),
                $sourceSite->language,
                $targetSite->language,
                $this->buildContext($source, $sourceSite, $targetSite),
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

        $this->saveRecord($record, $source, $target, $targetSiteId, $isDraftMode, $ctx);

        return [
            'translated' => count($ctx->units),
            'skipped' => $ctx->skipped,
            'targetElementId' => $target->id,
            'isDraft' => $mode === Settings::MODE_DRAFT,
        ];
    }

    /**
     * Enforces the acting user's element permissions.
     *
     * The plugin's own `ai-translator:translate` permission only says "may use
     * this tool" — it must not become a way to read or rewrite content the user
     * cannot otherwise touch. Craft's canView/canSave also cover site access
     * (editSite), so this gates the source site, the target site, and the
     * section/group/global-set the element belongs to.
     *
     * @throws TranslationException
     */
    private function authorize(
        ElementInterface $source,
        ElementInterface $target,
        string $mode,
        ?int $authorizeUserId,
    ): void {
        if ($authorizeUserId === null) {
            return;
        }

        $user = Craft::$app->getUsers()->getUserById($authorizeUserId);

        if (!$user) {
            throw new TranslationException('The user this translation runs as no longer exists.', retryable: false);
        }

        $elements = Craft::$app->getElements();

        if (!$elements->canView($source, $user)) {
            throw new TranslationException(
                Craft::t('ai-translator', 'You don’t have permission to read this content in the source site.'),
                retryable: false,
            );
        }

        $allowed = $mode === Settings::MODE_DRAFT
            ? ($elements->canCreateDrafts($target, $user) || $elements->canSave($target, $user))
            : $elements->canSave($target, $user);

        if (!$allowed) {
            throw new TranslationException(
                Craft::t('ai-translator', 'You don’t have permission to edit this content in the target site.'),
                retryable: false,
            );
        }
    }

    /**
     * Reuses the draft from a previous AI-translation run when it still
     * exists; otherwise creates a fresh one. Prevents stacking a new draft
     * per run (and per queue retry).
     *
     * A draft is a snapshot of the element in *every* site, and applying it
     * writes all of those site copies back. A reused draft that has been
     * sitting around therefore carries stale copies of the other sites. Before
     * writing into it again, those copies are rewritten from the live element
     * (see DraftSyncService) and Craft's own canonical merge runs for the
     * target site, so this run works from current content.
     *
     * @return array{0: ElementInterface, 1: bool} the draft, and whether it was just created
     */
    private function obtainDraft(
        ElementInterface $target,
        ?TranslationRecord $record,
        Site $sourceSite,
        ?int $creatorId,
    ): array {
        if ($record?->draftId) {
            // Note: a draft is its own element; don't filter on the canonical id
            $existing = $target::find()
                ->draftId($record->draftId)
                ->siteId($target->siteId)
                ->status(null)
                ->one();

            if ($existing) {
                AiTranslator::getInstance()->draftSync->syncOtherSitesFromLive($existing, $target->siteId);

                if ($existing::trackChanges() && ElementHelper::isOutdated($existing)) {
                    Craft::$app->getElements()->mergeCanonicalChanges($existing);

                    // mergeCanonicalChanges() saves the draft; reload so field
                    // values and change tracking reflect the merged state
                    $existing = $target::find()
                        ->draftId($record->draftId)
                        ->siteId($target->siteId)
                        ->status(null)
                        ->one() ?? $existing;
                }

                return [$existing, false];
            }
        }

        $draft = Craft::$app->getDrafts()->createDraft(
            $target,
            $creatorId,
            Craft::t('ai-translator', 'AI translation from {site}', ['site' => $sourceSite->name]),
            Craft::t('ai-translator', 'Machine translated from {language}. Review before publishing.', ['language' => $sourceSite->language]),
        );

        return [$draft, true];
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
        bool $isDraftMode,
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

        if ($isDraftMode) {
            $record->draftId = $target->draftId;
            $record->draftFieldHashes = Json::encode($hashes);
        } else {
            // Applying content to the canonical supersedes whatever a draft held
            $record->draftId = null;
            $record->draftFieldHashes = null;
            $record->fieldHashes = Json::encode($hashes);
        }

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
                    'item' => new TranslationItem($sourceTitle, label: 'Page title'),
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
                $ctx->matrixData[$handle] = [];
                $before = $ctx->changeCount();
                $this->collectMatrixData($source, $target, $handle, $handle . '.', $field->name, $ctx, $ctx->matrixData[$handle]);

                if ($ctx->changeCount() > $before) {
                    $ctx->finalizers[] = function () use ($target, $handle, $ctx): void {
                        $target->setFieldValue($handle, $ctx->matrixData[$handle]);
                    };
                }
                continue;
            }

            // Content Block: its own nested fields, written back as ['fields' => …]
            if ($this->fieldIs($field, ContentBlock::class)) {
                $ctx->matrixData[$handle] = ['fields' => []];
                $before = $ctx->changeCount();
                $this->collectContentBlockData($source, $target, $handle, $handle . '.', $field->name, $ctx, $ctx->matrixData[$handle]);

                if ($ctx->changeCount() > $before) {
                    $ctx->finalizers[] = function () use ($target, $handle, $ctx): void {
                        $target->setFieldValue($handle, $ctx->matrixData[$handle]);
                    };
                }
                continue;
            }

            if (!$field->getIsTranslatable($source)) {
                continue;
            }

            // Table cells and link texts: written back as the field's serialized value
            if ($this->isStructured($field)) {
                $ctx->matrixData[$handle] = null;
                if ($this->collectStructured($field, $source, $target, $handle, $field->name, $ctx, $ctx->matrixData[$handle])) {
                    $ctx->finalizers[] = function () use ($target, $handle, $ctx): void {
                        $target->setFieldValue($handle, $ctx->matrixData[$handle]);
                    };
                }
                continue;
            }

            if ($format = $this->textFormatForField($field)) {
                $sourceValue = (string)$source->getFieldValue($handle);

                if ($this->shouldTranslate($handle, $sourceValue, (string)$target->getFieldValue($handle), $ctx)) {
                    $ctx->units[] = [
                        'key' => $handle,
                        'item' => new TranslationItem($sourceValue, $format, $field->name, self::charLimit($field)),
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
        string $labelPrefix,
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

        // Matrix fields that don't propagate (each site has its own blocks):
        // when the target has none yet, copy every source block and translate
        // its text. When it has some, its layout is the editor's: only
        // translate the blocks both sides share.
        if ($targetNested === [] && $sourceNested !== []) {
            foreach ($sourceNested as $i => $nested) {
                $out['new' . ($i + 1)] = [];
                $this->collectNewNestedEntryData(
                    $nested,
                    $keyPrefix . $nested->id . '.',
                    $labelPrefix . ' › ' . $nested->getType()->name,
                    $ctx,
                    $out['new' . ($i + 1)],
                );
            }
            $ctx->created += count($sourceNested);
            return;
        }

        // Match nested entries across sites/drafts via their canonical id
        $sourceByCanonicalId = [];
        foreach ($sourceNested as $nested) {
            $sourceByCanonicalId[$nested->getCanonicalId()] = $nested;
        }

        // Fields that don't propagate give each site its own nested entries,
        // so nothing matches by id. When the blocks line up (same types in
        // the same order, e.g. copied by an earlier run) pair them by position.
        $byPosition = null;
        $anyIdMatch = false;
        foreach ($targetNested as $nested) {
            if (isset($sourceByCanonicalId[$nested->getCanonicalId()])) {
                $anyIdMatch = true;
                break;
            }
        }

        if (!$anyIdMatch && count($targetNested) === count($sourceNested)) {
            $typesOf = static fn(array $entries) => array_map(static fn(Entry $e) => $e->getType()->handle, $entries);

            if ($typesOf($targetNested) === $typesOf(array_values($sourceNested))) {
                $byPosition = array_values($sourceNested);
            }
        }

        foreach (array_values($targetNested) as $position => $nested) {
            $out[$nested->id] = [
                'type' => $nested->getType()->handle,
                'enabled' => (bool)$nested->enabled,
                'fields' => [],
            ];

            $sourceMatch = $byPosition !== null
                ? $byPosition[$position]
                : ($sourceByCanonicalId[$nested->getCanonicalId()] ?? null);

            if ($sourceMatch) {
                // Key on the canonical (source) nested id: stable across sites and drafts
                $nestedPrefix = $keyPrefix . $sourceMatch->id . '.';
                $nestedLabel = $labelPrefix . ' › ' . $nested->getType()->name;
                $this->collectNestedEntryData($sourceMatch, $nested, $nestedPrefix, $nestedLabel, $ctx, $out[$nested->id]);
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
        string $labelPrefix,
        CollectContext $ctx,
        array &$entryData,
    ): void {
        if ($this->isTitleTranslatable($source)) {
            $sourceTitle = (string)$source->title;

            if ($this->shouldTranslate($keyPrefix . 'title', $sourceTitle, (string)$target->title, $ctx)) {
                $ctx->units[] = [
                    'key' => $keyPrefix . 'title',
                    'item' => new TranslationItem($sourceTitle, label: $labelPrefix . ' › Title'),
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
                $before = $ctx->changeCount();
                $this->collectMatrixData($source, $target, $handle, $keyPrefix . $handle . '.', $labelPrefix . ' › ' . $field->name, $ctx, $entryData['fields'][$handle]);

                // Setting a Matrix value replaces the full set of nested entries,
                // so only include it when something in it will actually change
                if ($ctx->changeCount() === $before) {
                    unset($entryData['fields'][$handle]);
                }
                continue;
            }

            if ($this->fieldIs($field, ContentBlock::class)) {
                $entryData['fields'][$handle] = ['fields' => []];
                $before = $ctx->changeCount();
                $this->collectContentBlockData($source, $target, $handle, $keyPrefix . $handle . '.', $labelPrefix . ' › ' . $field->name, $ctx, $entryData['fields'][$handle]);

                if ($ctx->changeCount() === $before) {
                    unset($entryData['fields'][$handle]);
                }
                continue;
            }

            if (!$field->getIsTranslatable($source)) {
                continue;
            }

            if ($this->isStructured($field)) {
                $entryData['fields'][$handle] = null;
                if (!$this->collectStructured($field, $source, $target, $keyPrefix . $handle, $labelPrefix . ' › ' . $field->name, $ctx, $entryData['fields'][$handle])) {
                    unset($entryData['fields'][$handle]);
                }
                continue;
            }

            if ($format = $this->textFormatForField($field)) {
                $sourceValue = (string)$source->getFieldValue($handle);
                $key = $keyPrefix . $handle;

                if ($this->shouldTranslate($key, $sourceValue, (string)$target->getFieldValue($handle), $ctx)) {
                    $ctx->units[] = [
                        'key' => $key,
                        'item' => new TranslationItem($sourceValue, $format, $labelPrefix . ' › ' . $field->name, self::charLimit($field)),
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
     * POST-style data for a new nested entry in the target, copied from a
     * source nested entry: text fields are translated, Matrix and Content
     * Block fields are copied recursively, everything else (assets, links,
     * switches, tables) is copied as is. Fills $data in place, since
     * translation units write into it by reference.
     */
    private function collectNewNestedEntryData(
        Entry $source,
        string $keyPrefix,
        string $labelPrefix,
        CollectContext $ctx,
        array &$data,
    ): void {
        $type = $source->getType();
        $data = ['type' => $type->handle, 'enabled' => (bool)$source->enabled, 'fields' => []];

        if ($type->hasTitleField) {
            $sourceTitle = (string)$source->title;
            $data['title'] = $sourceTitle;

            if ($this->isTitleTranslatable($source) && trim($sourceTitle) !== '') {
                $ctx->sourceHashes[$keyPrefix . 'title'] = sha1(trim($sourceTitle));
                $ctx->units[] = [
                    'key' => $keyPrefix . 'title',
                    'item' => new TranslationItem($sourceTitle, label: $labelPrefix . ' › Title'),
                    'apply' => function (string $translation) use (&$data): void {
                        $data['title'] = $translation;
                    },
                ];
            }
        }

        $this->collectNewFieldsData($source, $keyPrefix, $labelPrefix, $ctx, $data['fields']);
    }

    /**
     * @see collectNewNestedEntryData()
     */
    private function collectNewFieldsData(
        ElementInterface $source,
        string $keyPrefix,
        string $labelPrefix,
        CollectContext $ctx,
        array &$fields,
    ): void {
        foreach ($source->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $handle = $field->handle;
            $label = $labelPrefix . ' › ' . $field->name;

            try {
                if ($field instanceof Matrix) {
                    $fields[$handle] = [];
                    foreach ($source->getFieldValue($handle)->status(null)->all() as $i => $nested) {
                        $fields[$handle]['new' . ($i + 1)] = [];
                        $this->collectNewNestedEntryData(
                            $nested,
                            $keyPrefix . $handle . '.' . $nested->id . '.',
                            $label . ' › ' . $nested->getType()->name,
                            $ctx,
                            $fields[$handle]['new' . ($i + 1)],
                        );
                    }
                    continue;
                }

                if ($this->fieldIs($field, ContentBlock::class)) {
                    $block = $source->getFieldValue($handle);
                    $fields[$handle] = ['fields' => []];
                    if ($block instanceof ElementInterface) {
                        $this->collectNewFieldsData($block, $keyPrefix . $handle . '.', $label, $ctx, $fields[$handle]['fields']);
                    }
                    continue;
                }

                if ($this->isStructured($field) && $field->getIsTranslatable($source)) {
                    $fields[$handle] = null;
                    if (!$this->collectStructured($field, $source, null, $keyPrefix . $handle, $label, $ctx, $fields[$handle])) {
                        $fields[$handle] = $field->serializeValue($source->getFieldValue($handle), $source);
                    }
                    continue;
                }

                $format = $this->textFormatForField($field);
                $sourceValue = $format ? (string)$source->getFieldValue($handle) : '';

                if ($format && $field->getIsTranslatable($source) && trim($sourceValue) !== '') {
                    $key = $keyPrefix . $handle;
                    $fields[$handle] = $sourceValue;
                    $ctx->sourceHashes[$key] = sha1(trim($sourceValue));
                    $ctx->units[] = [
                        'key' => $key,
                        'item' => new TranslationItem($sourceValue, $format, $label, self::charLimit($field)),
                        'apply' => function (string $translation) use (&$fields, $handle): void {
                            $fields[$handle] = $translation;
                        },
                    ];
                    continue;
                }

                $fields[$handle] = $field->serializeValue($source->getFieldValue($handle), $source);
            } catch (\Throwable $e) {
                Craft::warning("Could not copy field \"{$handle}\" into a new nested entry: {$e->getMessage()}", __METHOD__);
            }
        }
    }

    /**
     * Collects units for the fields inside a Content Block field (Craft 5.8+).
     * $data is the field's POST-style value: ['fields' => [handle => value]].
     * Craft loads the existing block and only overwrites the fields given, so
     * untouched fields stay as they are; nested Matrix and Content Block
     * fields are handled recursively.
     */
    private function collectContentBlockData(
        ElementInterface $owner,
        ElementInterface $targetOwner,
        string $handle,
        string $keyPrefix,
        string $labelPrefix,
        CollectContext $ctx,
        array &$data,
    ): void {
        try {
            $source = $owner->getFieldValue($handle);
            $target = $targetOwner->getFieldValue($handle);
        } catch (\Throwable $e) {
            Craft::warning("Could not load Content Block field \"{$handle}\": {$e->getMessage()}", __METHOD__);
            return;
        }

        if (!$source instanceof ElementInterface || !$target instanceof ElementInterface) {
            return;
        }

        foreach ($source->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $innerHandle = $field->handle;
            $label = $labelPrefix . ' › ' . $field->name;

            if ($field instanceof Matrix) {
                $data['fields'][$innerHandle] = [];
                $before = $ctx->changeCount();
                $this->collectMatrixData($source, $target, $innerHandle, $keyPrefix . $innerHandle . '.', $label, $ctx, $data['fields'][$innerHandle]);

                if ($ctx->changeCount() === $before) {
                    unset($data['fields'][$innerHandle]);
                }
                continue;
            }

            if ($this->fieldIs($field, ContentBlock::class)) {
                $data['fields'][$innerHandle] = ['fields' => []];
                $before = $ctx->changeCount();
                $this->collectContentBlockData($source, $target, $innerHandle, $keyPrefix . $innerHandle . '.', $label, $ctx, $data['fields'][$innerHandle]);

                if ($ctx->changeCount() === $before) {
                    unset($data['fields'][$innerHandle]);
                }
                continue;
            }

            if (!$field->getIsTranslatable($source)) {
                continue;
            }

            if ($this->isStructured($field)) {
                $data['fields'][$innerHandle] = null;
                if (!$this->collectStructured($field, $source, $target, $keyPrefix . $innerHandle, $label, $ctx, $data['fields'][$innerHandle])) {
                    unset($data['fields'][$innerHandle]);
                }
                continue;
            }

            $format = $this->textFormatForField($field);

            if (!$format) {
                continue;
            }

            $sourceValue = (string)$source->getFieldValue($innerHandle);
            $key = $keyPrefix . $innerHandle;

            if ($this->shouldTranslate($key, $sourceValue, (string)$target->getFieldValue($innerHandle), $ctx)) {
                $ctx->units[] = [
                    'key' => $key,
                    'item' => new TranslationItem($sourceValue, $format, $label, self::charLimit($field)),
                    'apply' => function (string $translation) use (&$data, $innerHandle): void {
                        $data['fields'][$innerHandle] = $translation;
                    },
                ];
            } elseif (trim($sourceValue) !== '') {
                $ctx->skipped++;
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
                        'item' => new TranslationItem(
                            $sourceText,
                            label: ['seoTitle' => 'SEO meta title', 'seoDescription' => 'SEO meta description', 'seoKeywords' => 'SEO keywords (comma-separated)'][$property],
                            maxLength: self::SEO_MAX_LENGTH[$property] ?? null,
                        ),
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
        return self::textFormatFor($field);
    }

    public static function textFormatFor(FieldInterface $field): ?string
    {
        if ($field instanceof PlainText) {
            return TranslationItem::FORMAT_TEXT;
        }

        if (self::isA($field, self::CKEDITOR_FIELD) || self::isA($field, self::REDACTOR_FIELD)) {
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
        return self::isA($field, $class);
    }

    private static function isA(FieldInterface $field, string $class): bool
    {
        return class_exists($class) && $field instanceof $class;
    }

    /** Table column types that hold translatable text. */
    private const TABLE_TEXT_COLUMNS = ['singleline', 'multiline', 'heading'];

    /** Link attributes that hold translatable text (besides the URL itself). */
    private const LINK_TEXT_ATTRIBUTES = ['label' => 'Link text', 'title' => 'Link title', 'ariaLabel' => 'Link aria-label'];

    private function isStructured(FieldInterface $field): bool
    {
        return $field instanceof Table || $field instanceof Link;
    }

    /**
     * Collects units for the text inside a Table or Link field. $slot gets
     * the field's serialized value with the translations written into it.
     *
     * Tables take their rows from the source; cells already translated in
     * the target (deviating, untracked) are kept, as with text fields.
     * Links keep the target's own link (a page in that site) and only get
     * their texts translated.
     *
     * @return bool whether anything will be translated
     */
    private function collectStructured(
        FieldInterface $field,
        ElementInterface $source,
        ?ElementInterface $target,
        string $key,
        string $label,
        CollectContext $ctx,
        mixed &$slot,
    ): bool {
        $before = count($ctx->units);

        try {
            if ($field instanceof Table) {
                $sourceRows = array_values((array)$field->serializeValue($source->getFieldValue($field->handle), $source));
                $targetRows = $target ? array_values((array)$field->serializeValue($target->getFieldValue($field->handle), $target)) : [];
                $slot = $sourceRows;

                $textColumns = array_keys(array_filter(
                    (array)$field->columns,
                    static fn($column) => in_array($column['type'] ?? '', self::TABLE_TEXT_COLUMNS, true),
                ));

                foreach ($sourceRows as $row => $cells) {
                    foreach ($textColumns as $column) {
                        $sourceText = (string)($cells[$column] ?? '');
                        $targetText = (string)($targetRows[$row][$column] ?? '');
                        $cellKey = "{$key}.{$row}.{$column}";

                        if ($this->shouldTranslate($cellKey, $sourceText, $targetText, $ctx)) {
                            $ctx->units[] = [
                                'key' => $cellKey,
                                'item' => new TranslationItem($sourceText, label: $label . ' › ' . ($field->columns[$column]['heading'] ?? $column)),
                                'apply' => function (string $translation) use (&$slot, $row, $column): void {
                                    $slot[$row][$column] = $translation;
                                },
                            ];
                        } elseif (trim($targetText) !== '') {
                            // Keep the target's own translation of this cell
                            $slot[$row][$column] = $targetText;
                            if (trim($sourceText) !== '') {
                                $ctx->skipped++;
                            }
                        }
                    }
                }
            } elseif ($field instanceof Link) {
                $sourceLink = $source->getFieldValue($field->handle);
                $targetLink = $target?->getFieldValue($field->handle);
                $base = $targetLink ?? $sourceLink;

                if (!$sourceLink || !$base) {
                    return false;
                }

                $slot = (array)$field->serializeValue($base, $target ?? $source);

                foreach (self::LINK_TEXT_ATTRIBUTES as $attribute => $attributeLabel) {
                    $sourceText = (string)($attribute === 'label' ? $sourceLink->getLabel(true) : ($sourceLink->$attribute ?? ''));
                    $targetText = $targetLink
                        ? (string)($attribute === 'label' ? $targetLink->getLabel(true) : ($targetLink->$attribute ?? ''))
                        : '';
                    $attributeKey = "{$key}.{$attribute}";

                    if ($this->shouldTranslate($attributeKey, $sourceText, $targetText, $ctx)) {
                        $ctx->units[] = [
                            'key' => $attributeKey,
                            'item' => new TranslationItem($sourceText, label: $label . ' › ' . $attributeLabel),
                            'apply' => function (string $translation) use (&$slot, $attribute): void {
                                $slot[$attribute] = $translation;
                            },
                        ];
                    } elseif (trim($sourceText) !== '') {
                        $ctx->skipped++;
                    }
                }
            }
        } catch (\Throwable $e) {
            Craft::warning("Could not read field \"{$field->handle}\" for translation: {$e->getMessage()}", __METHOD__);
            return false;
        }

        return count($ctx->units) > $before;
    }

    private static function charLimit(FieldInterface $field): ?int
    {
        return $field instanceof PlainText && $field->charLimit ? (int)$field->charLimit : null;
    }

    /**
     * Page context, per-language glossary/tone and example translations
     * for one element run.
     */
    private function buildContext(ElementInterface $source, Site $sourceSite, Site $targetSite): TranslationContext
    {
        $settings = AiTranslator::getInstance()->getSettings();

        $pageType = '';
        try {
            if ($source instanceof Entry) {
                $pageType = trim(($source->getSection()?->name ?? '') . ' › ' . $source->getType()->name, ' ›');
            } elseif ($source instanceof Category) {
                $pageType = 'Category: ' . $source->getGroup()->name;
            } elseif ($source instanceof GlobalSet) {
                $pageType = 'Global content: ' . $source->name;
            }
        } catch (\Throwable) {
        }

        return new TranslationContext(
            // Site names are often just the language ("Nederlands"); the system name is the brand
            siteName: Craft::$app->getSystemName(),
            pageTitle: $source::hasTitles() ? (string)$source->title : '',
            pageType: $pageType,
            glossary: AiTranslator::getInstance()->vocabulary->get()->getTermTranslationsFor($targetSite->language),
            tone: AiTranslator::getInstance()->vocabulary->get()->getToneFor($targetSite->language),
            examples: $settings->useExamples
                ? AiTranslator::getInstance()->examples->collect($source, $targetSite, $settings->exampleCount)
                : [],
        );
    }
}
