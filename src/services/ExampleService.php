<?php

namespace recranet\aitranslator\services;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Category;
use craft\elements\Entry;
use craft\models\Site;
use recranet\aitranslator\records\TranslationRecord;
use yii\base\Component;

/**
 * Finds existing translations on the site to use as style and terminology
 * examples: source/target pairs of titles and text fields from sibling
 * elements (same section or category group first, then the rest of the site).
 *
 * Only human-made translations qualify. Elements this plugin translated
 * live for the target site are excluded, so the AI never learns from its
 * own output — the examples are the reviewed translations an editor or
 * native speaker wrote or approved.
 */
class ExampleService extends Component
{
    /** Candidate elements to inspect per query. */
    private const CANDIDATES = 40;

    /** Max pairs taken from one element, so examples cover several pages. */
    private const PAIRS_PER_ELEMENT = 2;

    /** Texts shorter than this say little about style. */
    private const MIN_CHARS = 12;

    /** @var array<string, array> */
    private array $cache = [];

    /**
     * @return array<array{source: string, target: string}>
     */
    public function collect(ElementInterface $source, Site $targetSite, int $limit): array
    {
        if ($limit <= 0 || !($source instanceof Entry || $source instanceof Category)) {
            return [];
        }

        $scope = $source instanceof Entry ? 'section:' . $source->sectionId : 'group:' . $source->groupId;
        $cacheKey = implode('|', [$scope, $source->siteId, $targetSite->id, $limit, $source->id]);

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        try {
            $excludeIds = $this->aiTranslatedIds($targetSite->id);
            $excludeIds[] = $source->id;

            $pairs = $this->pairsFrom($this->siblingQuery($source, true), $source, $targetSite, $excludeIds, $limit);

            // Too few in this section: fill up from the rest of the site
            if (count($pairs) < $limit && $source instanceof Entry) {
                $pairs = array_merge(
                    $pairs,
                    $this->pairsFrom($this->siblingQuery($source, false), $source, $targetSite, $excludeIds, $limit - count($pairs), $pairs),
                );
            }
        } catch (\Throwable $e) {
            Craft::warning("Could not collect example translations: {$e->getMessage()}", __METHOD__);
            $pairs = [];
        }

        return $this->cache[$cacheKey] = $pairs;
    }

    private function siblingQuery(ElementInterface $source, bool $sameScope): \craft\elements\db\ElementQueryInterface
    {
        $query = $source::find()
            ->siteId($source->siteId)
            ->status('live')
            ->orderBy(['elements.dateUpdated' => SORT_DESC])
            ->limit(self::CANDIDATES);

        if ($source instanceof Entry) {
            // Top-level entries only; nested Matrix entries have no section
            $query->sectionId($sameScope ? $source->sectionId : ['not', $source->sectionId]);
        } elseif ($source instanceof Category) {
            $query->groupId($source->groupId);
        }

        return $query;
    }

    /**
     * @param int[] $excludeIds
     * @param array<array{source: string, target: string}> $existing
     * @return array<array{source: string, target: string}>
     */
    private function pairsFrom(
        \craft\elements\db\ElementQueryInterface $query,
        ElementInterface $source,
        Site $targetSite,
        array $excludeIds,
        int $limit,
        array $existing = [],
    ): array {
        if ($limit <= 0) {
            return [];
        }

        $candidates = $query->id(['not', ...$excludeIds])->all();

        if ($candidates === []) {
            return [];
        }

        $targets = $source::find()
            ->id(array_map(static fn($e) => $e->id, $candidates))
            ->siteId($targetSite->id)
            ->status(null)
            ->indexBy('id')
            ->all();

        $seen = [];
        foreach ($existing as $pair) {
            $seen[$pair['source']] = true;
        }

        $pairs = [];

        foreach ($candidates as $candidate) {
            $target = $targets[$candidate->id] ?? null;

            if (!$target) {
                continue;
            }

            $taken = 0;

            foreach ($this->textPairs($candidate, $target) as $pair) {
                if (isset($seen[$pair['source']])) {
                    continue;
                }

                $seen[$pair['source']] = true;
                $pairs[] = $pair;
                $taken++;

                if (count($pairs) >= $limit) {
                    return $pairs;
                }

                if ($taken >= self::PAIRS_PER_ELEMENT) {
                    break;
                }
            }
        }

        return $pairs;
    }

    /**
     * Source/target pairs of an element's title and top-level text fields
     * where the target really is a translation (differs from the source).
     * Body text first: it shows tone and style better than a title.
     *
     * @return \Generator<array{source: string, target: string}>
     */
    private function textPairs(ElementInterface $source, ElementInterface $target): \Generator
    {
        foreach ($source->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            // Text inside Content Block fields (intro, SEO texts) counts too
            if ($field instanceof \craft\fields\ContentBlock) {
                try {
                    $sourceBlock = $source->getFieldValue($field->handle);
                    $targetBlock = $target->getFieldValue($field->handle);
                } catch (\Throwable) {
                    continue;
                }

                if ($sourceBlock instanceof ElementInterface && $targetBlock instanceof ElementInterface) {
                    yield from $this->textPairs($sourceBlock, $targetBlock);
                }
                continue;
            }

            if (!$field->getIsTranslatable($source) || !ElementTranslatorService::textFormatFor($field)) {
                continue;
            }

            $pair = $this->pair(
                (string)$source->getFieldValue($field->handle),
                (string)$target->getFieldValue($field->handle),
            );

            if ($pair) {
                yield $pair;
            }
        }

        if ($source::hasTitles() && !$source instanceof \craft\elements\ContentBlock) {
            $pair = $this->pair((string)$source->title, (string)$target->title);

            if ($pair) {
                yield $pair;
            }
        }
    }

    /**
     * @return array{source: string, target: string}|null
     */
    private function pair(string $source, string $target): ?array
    {
        $source = self::plain($source);
        $target = self::plain($target);

        if (mb_strlen($source) < self::MIN_CHARS || $target === '' || $source === $target) {
            return null;
        }

        return ['source' => $source, 'target' => $target];
    }

    /**
     * Examples are a style reference: plain text reads better and
     * truncates safely, unlike HTML.
     */
    private static function plain(string $value): string
    {
        $value = html_entity_decode(strip_tags(preg_replace('/<\/(p|h[1-6]|li|div)>|<br\s*\/?>/i', "$0\n", $value)), ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace(["/[ \t]+/", "/\n\s*\n+/"], [' ', "\n"], $value));
    }

    /**
     * Elements this plugin translated live into the target site.
     *
     * @return int[]
     */
    private function aiTranslatedIds(int $targetSiteId): array
    {
        return array_map('intval', TranslationRecord::find()
            ->select('elementId')
            ->where(['targetSiteId' => $targetSiteId])
            ->andWhere(['not', ['fieldHashes' => null]])
            ->andWhere(['not', ['fieldHashes' => '[]']])
            ->column());
    }
}
