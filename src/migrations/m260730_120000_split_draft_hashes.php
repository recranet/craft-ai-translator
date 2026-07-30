<?php

namespace recranet\aitranslator\migrations;

use craft\db\Migration;

/**
 * Tracks draft-mode and live-mode translations separately, and widens the hash
 * columns so Matrix-heavy elements can't overflow them.
 */
class m260730_120000_split_draft_hashes extends Migration
{
    public function safeUp(): bool
    {
        $table = '{{%aitranslator_translations}}';

        if (!$this->db->columnExists($table, 'draftFieldHashes')) {
            $this->addColumn($table, 'draftFieldHashes', $this->mediumText()->after('fieldHashes'));
        }

        $this->alterColumn($table, 'fieldHashes', $this->mediumText());

        // Existing rows can't be attributed to draft or live mode, so drop their
        // hashes: the value-comparison fallback re-derives the state safely.
        $this->update($table, ['fieldHashes' => null], ['not', ['draftId' => null]]);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m260730_120000_split_draft_hashes cannot be reverted.\n";

        return false;
    }
}
