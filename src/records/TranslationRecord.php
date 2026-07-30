<?php

namespace recranet\aitranslator\records;

use craft\db\ActiveRecord;

/**
 * Tracks the AI-translation state of an element for a target site.
 *
 * @property int $id
 * @property int $elementId Canonical element id
 * @property int $targetSiteId
 * @property int $sourceSiteId
 * @property int|null $draftId Draft the translation was written to (draft mode)
 * @property string|null $fieldHashes JSON map of unit key => sha1 of the source value, for content written to the canonical element
 * @property string|null $draftFieldHashes Same, for content written to the draft in $draftId
 */
class TranslationRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%aitranslator_translations}}';
    }
}
