<?php

namespace recranet\aitranslator\services;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\ElementHelper;
use yii\base\Component;

/**
 * Keeps AI-translation drafts from clobbering other sites when they are applied.
 *
 * A Craft draft is a copy of the element in every site, and applying it writes
 * all of those copies back to the live element. Craft tries to merge live
 * changes into the draft first, but that merge misses edits to Matrix blocks
 * that were also touched in the draft — even when the draft touched them in a
 * different site (craftcms/cms#9962, still reproducible on Craft 5.11). An AI
 * translation draft touches every translated block in the target site, so a
 * concurrent live edit of such a block in another site is lost on apply.
 *
 * A translation draft only legitimately changes its target site. So right
 * before Craft applies one, every other site copy in the draft tree (the draft
 * itself and each nested draft element under it) is rewritten from the live
 * element. Applying then writes the live values back unchanged.
 */
class DraftSyncService extends Component
{
    /**
     * Rewrites the draft's copies for every site except $targetSiteId so they
     * match the live element, title/slug and non-Matrix fields included.
     * Matrix content is covered by the nested derivatives in the same tree.
     *
     * @return int number of element/site copies rewritten
     */
    public function syncOtherSitesFromLive(ElementInterface $draft, int $targetSiteId): int
    {
        if (!$draft->getIsDraft() || !$draft->id) {
            return 0;
        }

        // Every element owned (recursively) by the draft: nested Matrix entries etc.
        $treeIds = [$draft->id];
        $frontier = $treeIds;

        while ($frontier !== []) {
            $frontier = (new Query())
                ->select('elementId')
                ->from(Table::ELEMENTS_OWNERS)
                ->where(['ownerId' => $frontier])
                ->column();
            $frontier = array_values(array_diff($frontier, $treeIds));
            $treeIds = array_merge($treeIds, $frontier);
        }

        // Only elements that derive from a live element can clobber it
        $derivatives = (new Query())
            ->select(['id', 'type', 'canonicalId'])
            ->from(Table::ELEMENTS)
            ->where(['id' => $treeIds, 'dateDeleted' => null])
            ->andWhere(['not', ['canonicalId' => null]])
            ->all();

        $siteIds = array_column(ElementHelper::supportedSitesForElement($draft), 'siteId');
        $elements = Craft::$app->getElements();
        $synced = 0;

        foreach ($siteIds as $siteId) {
            if ((int)$siteId === $targetSiteId) {
                continue;
            }

            foreach ($derivatives as $row) {
                /** @var class-string<ElementInterface> $class */
                $class = $row['type'];

                $derivative = $class::find()
                    ->id($row['id'])
                    ->siteId($siteId)
                    ->status(null)
                    ->drafts(null)
                    ->provisionalDrafts(null)
                    ->revisions(null)
                    ->one();
                $live = $class::find()
                    ->id($row['canonicalId'])
                    ->siteId($siteId)
                    ->status(null)
                    ->one();

                if (!$derivative || !$live) {
                    continue;
                }

                if ($class::hasTitles()) {
                    $derivative->title = $live->title;
                }

                $derivative->slug = $live->slug;

                foreach ($derivative->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                    // Matrix::copyValue() is a no-op by design; its blocks are synced as derivatives themselves
                    $field->copyValue($live, $derivative);
                }

                try {
                    // No propagation: each site copy is rewritten on its own
                    if ($elements->saveElement($derivative, false, false, false)) {
                        $synced++;
                    } else {
                        Craft::warning("Could not sync draft element {$derivative->id} in site {$siteId} from live: " . implode('; ', $derivative->getFirstErrors()), __METHOD__);
                    }
                } catch (\Throwable $e) {
                    Craft::warning("Could not sync draft element {$derivative->id} in site {$siteId} from live: {$e->getMessage()}", __METHOD__);
                }
            }
        }

        return $synced;
    }
}
