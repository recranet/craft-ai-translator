<?php

namespace recranet\aitranslator\migrations;

use craft\db\Migration;

/**
 * Adds the translation-tracking table for installs that predate it.
 */
class m260730_000000_create_translations_table extends Migration
{
    public function safeUp(): bool
    {
        return (new Install())->safeUp();
    }

    public function safeDown(): bool
    {
        echo "m260730_000000_create_translations_table cannot be reverted.\n";

        return false;
    }
}
