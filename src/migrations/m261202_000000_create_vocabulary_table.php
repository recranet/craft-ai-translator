<?php

namespace recranet\aitranslator\migrations;

use craft\db\Migration;

/**
 * Adds the vocabulary table (glossary, term translations, tone of voice),
 * which lives in the database so it can be edited on production.
 */
class m261202_000000_create_vocabulary_table extends Migration
{
    public function safeUp(): bool
    {
        // Install is idempotent: it only creates the tables that are missing
        return (new Install())->safeUp();
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%aitranslator_vocabulary}}');

        return true;
    }
}
